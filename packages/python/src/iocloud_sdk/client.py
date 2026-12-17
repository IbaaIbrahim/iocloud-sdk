import warnings
from datetime import date, datetime, timedelta, timezone
from enum import Enum
from typing import TYPE_CHECKING, Any, Final, Optional, Sequence
from urllib.parse import quote
from uuid import UUID

import httpx

from ._jwks import resolve_jwks_path
from .exceptions import (
    IOCloudAPIError,
    IOCloudAuthenticationError,
    IOCloudFederationError,
    IOCloudTokenExchangeError,
)
from .models import (
    SWITCH_KINDS,
    Capabilities,
    CapabilitySwitch,
    FederatedSession,
    IdentityProvider,
    PartnerToken,
    PlanSubscription,
    Skill,
    StandingEntry,
    SubjectTokenClaimNames,
    Tenant,
    TenantCredential,
    TenantPlan,
    TenantProfile,
    TenantSubscription,
    TenantToken,
    TenantTopup,
    TopupPackage,
    TopupPurchase,
    User,
)

if TYPE_CHECKING:  # Signing needs the optional federation extra; keep it lazy.
    from .federation import SubjectTokenIssuer

# RFC 8693 / RFC 7519 URNs that identify the exchange grant and token types.
TOKEN_EXCHANGE_GRANT_TYPE = "urn:ietf:params:oauth:grant-type:token-exchange"
JWT_TOKEN_TYPE = "urn:ietf:params:oauth:token-type:jwt"

_DEFAULT_ALLOWED_ALGORITHMS = ("RS256",)
_DEFAULT_TOKEN_MAX_AGE_SECONDS = 900

# list_standing_entries reads the platform's largest page until the listing
# ends. The cap only stops a runaway loop: one owner has at most ~50 active
# memories, so 50 pages of 100 leaves room for years of retired entries.
_STANDING_ENTRIES_PAGE_SIZE = 100
_STANDING_ENTRIES_MAX_PAGES = 50
# list_skills reads the platform's largest page the same way.
_SKILLS_PAGE_SIZE = 100
_SKILLS_MAX_PAGES = 50
# update_skill's fields: the request's own names.
_SKILL_FIELDS = (
    "name",
    "description",
    "instructions",
    "license",
    "compatibility",
    "metadata",
    "allowed_tools",
    "disallowed_tools",
    "status",
)


class _Unset(Enum):
    """The type of :data:`_UNSET`, an argument the caller left out."""

    UNSET = "UNSET"

    def __repr__(self) -> str:
        return "<unchanged>"


# update_standing_entry's expires_on default: None there means "clear it", so
# "leave it as it is" needs a value of its own.
_UNSET: Final = _Unset.UNSET


class IOCloudClient:
    """Synchronous client authenticated by partner client credentials.

    ``token_issuer`` is only needed for :meth:`federated_login`; supply it and
    the endpoint your frontend fetches its subject token from becomes a single
    call.
    """

    def __init__(
        self,
        *,
        client_id: str,
        client_secret: str,
        base_url: str,
        timeout: float = 30.0,
        http_client: httpx.Client | None = None,
        token_issuer: Optional["SubjectTokenIssuer"] = None,
    ) -> None:
        # The partner credentials are checked when they are first used rather than
        # here: publishing a JWKS and exchanging a subject token need no partner
        # token, so federation works before those credentials are configured.
        if not base_url.strip():
            raise ValueError("base_url must not be empty")

        self._client_id = client_id
        self._client_secret = client_secret
        self._base_url = base_url.rstrip("/")
        self._http = http_client or httpx.Client(timeout=timeout)
        self._owns_http_client = http_client is None
        self._token_issuer = token_issuer
        self._partner_token: PartnerToken | None = None
        self._tenant_tokens: dict[str, TenantToken] = {}

    def __enter__(self) -> "IOCloudClient":
        return self

    def __exit__(self, *_: object) -> None:
        self.close()

    def __repr__(self) -> str:
        return (
            f"IOCloudClient(client_id={self._client_id!r}, "
            f"client_secret='***', base_url={self._base_url!r})"
        )

    def close(self) -> None:
        if self._owns_http_client:
            self._http.close()

    def issue_partner_token(self, *, force_refresh: bool = False) -> PartnerToken:
        """Exchange client credentials for a partner token and cache it."""
        if not self._client_id.strip() or not self._client_secret.strip():
            raise ValueError(
                "This call needs partner client credentials. Construct the client"
                " with client_id and client_secret."
            )

        if not force_refresh and self._token_is_fresh(self._partner_token):
            assert self._partner_token is not None
            return self._partner_token

        data = self._request(
            "POST",
            "/v1/partner/auth/token",
            json={
                "client_id": self._client_id,
                "client_secret": self._client_secret,
            },
        )
        self._partner_token = PartnerToken.from_payload(data["token"])
        return self._partner_token

    def create_tenant(
        self,
        *,
        application_uuid: UUID | str,
        name: str,
        contact_email: str | None = None,
        external_id: str | None = None,
    ) -> Tenant:
        """Create a tenant (space) inside an application owned by the partner.

        The platform generates the tenant's slug from ``name`` and returns it
        as ``slug`` on the tenant. ``contact_email`` is optional: omit it for
        none.

        ``external_id`` is your own id for the organisation — the value your
        subject tokens carry in the tenant claim — and must be unique within
        the application. Omit it for a tenant nobody logs into yet and set it
        later with :meth:`set_tenant_external_id`.
        """
        payload: dict[str, Any] = {"name": name}
        if contact_email is not None:
            payload["contact_email"] = contact_email
        if external_id is not None:
            payload["external_id"] = external_id
        data = self._partner_request(
            "POST",
            f"/v1/partner/applications/{application_uuid}/tenants",
            json=payload,
        )
        return Tenant.from_payload(data["tenant"])

    def set_tenant_external_id(
        self,
        *,
        tenant_uuid: UUID | str,
        external_id: str | None,
    ) -> Tenant:
        """Set, change or clear the id your subject tokens carry for a tenant.

        A federated login resolves its tenant claim to the tenant of the
        identity provider's application whose ``external_id`` equals it, so
        this is what makes a tenant reachable. The id is unique within the
        application, and every provider of that application must sign the
        same one. ``external_id=None`` clears it, which stops federated logins
        into the tenant.
        """
        data = self._partner_request(
            "PATCH",
            f"/v1/partner/tenants/{tenant_uuid}/external-id",
            json={"external_id": external_id},
        )
        return Tenant.from_payload(data["tenant"])

    # ------------------------------------------------------------------
    # Tenant plans and subscriptions
    # ------------------------------------------------------------------

    def list_tenant_plans(
        self, *, page: int = 1, limit: int = 25
    ) -> list[TenantPlan]:
        """List the tenant plans this partner offers."""
        data = self._partner_request(
            "GET",
            "/v1/partner/plans/tenant",
            params={"page": page, "limit": limit},
        )
        return [TenantPlan.from_payload(item) for item in data.get("list", [])]

    def subscribe_tenant(
        self,
        *,
        tenant_uuid: UUID | str,
        plan_uuid: UUID | str,
        billing_cycle: str = "monthly",
        activate_now: bool = True,
        reference: str | None = None,
    ) -> TenantSubscription:
        """Put one of the partner's tenants on one of the partner's plans.

        Tenants are the partner's clients and never pay this platform, so the
        partner owns both halves of the flow. With ``activate_now`` (the
        default) the subscription is created AND activated in one call: the
        billing window opens and the tenant's plan balance is provisioned as
        ``quota.child_caps`` rows — the tenant's own cap from the plan's
        ``credits`` and one per active user from ``user_credits_cap``.

        Pass ``activate_now=False`` to record the intent first (status
        ``pending_payment``) and call :meth:`activate_tenant_subscription`
        once the client has actually paid. ``reference`` is free text kept in
        the platform's audit trail (invoice number, "included in retainer").
        """
        data = self._partner_request(
            "POST",
            "/v1/partner/plans/tenant/subscriptions",
            json={
                "tenant_uuid": str(tenant_uuid),
                "plan_uuid": str(plan_uuid),
                "billing_cycle": billing_cycle,
                "activate_now": activate_now,
                "reference": reference,
            },
        )
        return TenantSubscription.from_payload(data)

    def activate_tenant_subscription(
        self,
        *,
        subscription_uuid: UUID | str,
        reference: str | None = None,
    ) -> TenantSubscription:
        """Activate a pending tenant subscription and provision its balance.

        Call this after collecting payment from the tenant in your own
        billing system. Idempotent: activating an already-active subscription
        returns it unchanged with ``provisioned`` set to None.
        """
        data = self._partner_request(
            "POST",
            f"/v1/partner/plans/tenant/subscriptions/{subscription_uuid}/activate",
            json={"reference": reference},
        )
        return TenantSubscription.from_payload(data)

    def list_tenant_subscriptions(self) -> list[PlanSubscription]:
        """List every subscription held by this partner's tenants."""
        data = self._partner_request(
            "GET", "/v1/partner/plans/tenant/subscriptions"
        )
        return [
            PlanSubscription.from_payload(item)
            for item in data.get("subscriptions", [])
        ]

    # ------------------------------------------------------------------
    # Top-up packages: the credit bundles you sell your tenants
    # ------------------------------------------------------------------

    def list_topup_packages(
        self, *, page: int = 1, limit: int = 25
    ) -> list[TopupPackage]:
        """List the top-up packages this partner offers its tenants.

        These are the packages you authored. What the *platform* sells you is
        a separate catalogue, reached through the dashboard.
        """
        data = self._partner_request(
            "GET",
            "/v1/partner/topup-packages",
            params={"page": page, "limit": limit},
        )
        return [TopupPackage.from_payload(item) for item in data.get("list", [])]

    def create_topup_package(
        self,
        *,
        name: str,
        credits: int,
        price_cents: int,
        validity_days: int | None = None,
        plan_uuids: Sequence[UUID | str] = (),
    ) -> TopupPackage:
        """Create a credit bundle your tenants can buy.

        ``plan_uuids`` names your own tenant plans and is what lets two plans
        carry different offers: a package scoped to Bronze is invisible to a
        tenant on Silver. Pass none to offer it to every tenant.

        ``validity_days`` is how long the purchased credits stay spendable;
        omit it for credits that never expire.
        """
        data = self._partner_request(
            "POST",
            "/v1/partner/topup-packages",
            json={
                "name": name,
                "credits": credits,
                "price_cents": price_cents,
                "validity_days": validity_days,
                "plan_uuids": [str(plan_uuid) for plan_uuid in plan_uuids],
            },
        )
        return TopupPackage.from_payload(data["package"])

    def update_topup_package(
        self,
        *,
        package_uuid: UUID | str,
        name: str | None = None,
        credits: int | None = None,
        price_cents: int | None = None,
        validity_days: int | None = None,
        status: str | None = None,
        plan_uuids: Sequence[UUID | str] | None = None,
    ) -> TopupPackage:
        """Update one of your packages. Omitted fields are left unchanged.

        Editing changes what the package sells next, never what it already
        sold: existing purchases keep the credits snapshotted at purchase
        time. ``status="inactive"`` withdraws it from the catalogue.

        ``plan_uuids=None`` keeps the current scoping; ``plan_uuids=[]``
        clears it, putting the package back on offer to every tenant.
        """
        payload: dict[str, Any] = {
            key: value
            for key, value in (
                ("name", name),
                ("credits", credits),
                ("price_cents", price_cents),
                ("validity_days", validity_days),
                ("status", status),
            )
            if value is not None
        }
        if plan_uuids is not None:
            payload["plan_uuids"] = [str(plan_uuid) for plan_uuid in plan_uuids]
        data = self._partner_request(
            "PATCH", f"/v1/partner/topup-packages/{package_uuid}", json=payload
        )
        return TopupPackage.from_payload(data["package"])

    def grant_tenant_topup(
        self,
        *,
        tenant_uuid: UUID | str,
        package_uuid: UUID | str,
        activate_now: bool = True,
        reference: str | None = None,
    ) -> TenantTopup:
        """Sell one of your tenants a top-up.

        Same shape as :meth:`subscribe_tenant`, and for the same reason:
        tenants are your clients and never pay this platform, so you own both
        halves. With ``activate_now`` (the default) the credits are spendable
        when this returns — a ``topup`` credit pool owned by the tenant, drawn
        on before your own balance.

        Pass ``activate_now=False`` to record the purchase first (status
        ``pending``) and call :meth:`activate_tenant_topup` once the client
        has paid. ``reference`` is free text kept in the platform's audit
        trail (invoice number, "goodwill credit").

        The package must be one that tenant is actually offered, so a
        plan-scoped package cannot be granted to a tenant on the wrong plan.
        """
        data = self._partner_request(
            "POST",
            "/v1/partner/topups/tenant/purchases",
            json={
                "tenant_uuid": str(tenant_uuid),
                "package_uuid": str(package_uuid),
                "activate_now": activate_now,
                "reference": reference,
            },
        )
        return TenantTopup.from_payload(data)

    def activate_tenant_topup(
        self,
        *,
        transaction_uuid: UUID | str,
        reference: str | None = None,
    ) -> TenantTopup:
        """Activate a pending tenant top-up and provision its credit pool.

        Call this after collecting payment in your own billing system.
        Idempotent: activating an already-active purchase returns it unchanged
        with ``provisioned`` set to None, so a retry never grants the credits
        twice.
        """
        data = self._partner_request(
            "POST",
            f"/v1/partner/topups/tenant/purchases/{transaction_uuid}/activate",
            json={"reference": reference},
        )
        return TenantTopup.from_payload(data)

    def list_tenant_topups(self) -> list[TopupPurchase]:
        """List every top-up bought by one of this partner's tenants."""
        data = self._partner_request("GET", "/v1/partner/topups/tenant/purchases")
        return [
            TopupPurchase.from_payload(item) for item in data.get("purchases", [])
        ]

    # ------------------------------------------------------------------
    # Standing context: the instructions and memories every run is told
    # ------------------------------------------------------------------

    def list_standing_entries(
        self,
        tenant_uuid: UUID | str,
        *,
        user_uuid: UUID | str | None = None,
        include_retired: bool = False,
    ) -> list[StandingEntry]:
        """List a workspace's standing entries, or one user's.

        Without ``user_uuid`` these are the tenant's own entries, told to every
        one of its users; with it, that user's personal entries. Oldest first.
        Expired entries are included, flagged ``expired``; retired ones only
        with ``include_retired=True``.

        Reads every page, 100 entries at a time, and stops after 50 pages
        (5,000 entries) whatever the platform reports beyond them.
        """
        path = _standing_context_path(tenant_uuid, user_uuid)
        entries: list[StandingEntry] = []
        for page in range(_STANDING_ENTRIES_MAX_PAGES):
            data = self._partner_request(
                "GET",
                path,
                params={
                    "include_retired": "true" if include_retired else "false",
                    "limit": _STANDING_ENTRIES_PAGE_SIZE,
                    "offset": page * _STANDING_ENTRIES_PAGE_SIZE,
                },
            )
            listing = data.get("entries") or {}
            items = listing.get("items") or []
            entries.extend(StandingEntry.from_payload(item) for item in items)
            total = int((listing.get("pagination") or {}).get("total", 0))
            if len(items) < _STANDING_ENTRIES_PAGE_SIZE or len(entries) >= total:
                break
        return entries

    def get_standing_entry(
        self,
        tenant_uuid: UUID | str,
        entry_uuid: UUID | str,
        *,
        user_uuid: UUID | str | None = None,
    ) -> StandingEntry:
        """Read one standing entry of a workspace, or of one of its users.

        An entry of another owner is ``404 STANDING_ENTRY_NOT_FOUND``, exactly
        like one that does not exist.
        """
        data = self._partner_request(
            "GET", f"{_standing_context_path(tenant_uuid, user_uuid)}/{entry_uuid}"
        )
        return StandingEntry.from_payload(data["entry"])

    def create_standing_entry(
        self,
        tenant_uuid: UUID | str,
        *,
        kind: str,
        body: str,
        expires_on: date | str | None = None,
        user_uuid: UUID | str | None = None,
    ) -> StandingEntry:
        """Save an instruction or memory the assistant is told in every conversation.

        ``kind`` is ``"instruction"`` (a directive: "answer in formal German")
        or ``"memory"`` (a fact: "manages the Hamburg site"). Without
        ``user_uuid`` it is a workspace entry, told to every user of the
        tenant; with it, that user's own.

        ``expires_on`` is the last day it applies, inclusive, in UTC — a
        :class:`~datetime.date` or ``"YYYY-MM-DD"``; omit it for an entry that
        never expires. Each entry is stored as one line.

        The platform refuses an entry that does not fit with ``409
        STANDING_CONTEXT_FULL`` and a malformed one with ``422
        STANDING_ENTRY_INVALID``; the error's ``reason`` says which limit.
        """
        payload: dict[str, Any] = {"kind": kind, "body": body}
        if expires_on is not None:
            payload["expires_on"] = _iso_date(expires_on)
        data = self._partner_request(
            "POST", _standing_context_path(tenant_uuid, user_uuid), json=payload
        )
        return StandingEntry.from_payload(data["entry"])

    def update_standing_entry(
        self,
        tenant_uuid: UUID | str,
        entry_uuid: UUID | str,
        *,
        user_uuid: UUID | str | None = None,
        body: str | None = None,
        expires_on: date | str | None | _Unset = _UNSET,
        status: str | None = None,
    ) -> StandingEntry:
        """Change an entry's text or expiry, or retire it. Omitted fields are left unchanged.

        ``expires_on=None`` clears the expiry, so the entry never expires;
        leaving ``expires_on`` out keeps it. ``status="retired"`` stops the
        entry being told without deleting it, and ``status="active"`` brings
        it back. A change that changes nothing is ``422 STANDING_ENTRY_INVALID``
        with ``reason`` ``STANDING_ENTRY_NO_CHANGES``.
        """
        payload: dict[str, Any] = {}
        if body is not None:
            payload["body"] = body
        if expires_on is not _UNSET:
            payload["expires_on"] = (
                None if expires_on is None else _iso_date(expires_on)
            )
        if status is not None:
            payload["status"] = status
        data = self._partner_request(
            "PATCH",
            f"{_standing_context_path(tenant_uuid, user_uuid)}/{entry_uuid}",
            json=payload,
        )
        return StandingEntry.from_payload(data["entry"])

    def delete_standing_entry(
        self,
        tenant_uuid: UUID | str,
        entry_uuid: UUID | str,
        *,
        user_uuid: UUID | str | None = None,
    ) -> None:
        """Delete a standing entry for good.

        To stop an entry being told but keep it, retire it with
        :meth:`update_standing_entry` instead.
        """
        self._partner_request(
            "DELETE", f"{_standing_context_path(tenant_uuid, user_uuid)}/{entry_uuid}"
        )

    def list_capabilities(self, tenant_uuid: UUID | str, user_uuid: UUID | str) -> Capabilities:
        """What one user's chat can reach, each item saying whether the user left it on.

        The skills their runs can load, the partner's MCP servers that serve
        their application, and the active tools within their reach. A host's
        backend reads this on its user's behalf, for a picker behind the chat's
        ``/`` (:meth:`Capabilities.invocable_skills`) or a settings page of
        switches. Skills are named as a run names them: a stored skill's name,
        or an MCP server's as ``<server>:<skill>``.
        """
        data = self._partner_request(
            "GET", f"/v1/partner/tenants/{tenant_uuid}/users/{user_uuid}/capabilities"
        )
        return Capabilities.from_payload(data.get("capabilities") or {})

    def switch_off(
        self, tenant_uuid: UUID | str, user_uuid: UUID | str, *, kind: str, target: str
    ) -> CapabilitySwitch:
        """Switch an MCP server (every tool of it), a tool or a skill off for one user.

        A switch only narrows what the user is offered; switching off what
        already is changes nothing. ``kind`` is ``"mcp_server"``, ``"tool"`` or
        ``"skill"``; ``target`` the server's or the tool's uuid, or the skill's
        name as :meth:`list_capabilities` lists it. A target that names nothing
        is ``422 SWITCH_TARGET_INVALID``.
        """
        data = self._partner_request("PUT", _switch_path(tenant_uuid, user_uuid, kind, target))
        return CapabilitySwitch.from_payload(data["switch"])

    def switch_on(
        self, tenant_uuid: UUID | str, user_uuid: UUID | str, *, kind: str, target: str
    ) -> CapabilitySwitch:
        """Switch an MCP server, a tool or a skill back on for one user."""
        data = self._partner_request("DELETE", _switch_path(tenant_uuid, user_uuid, kind, target))
        return CapabilitySwitch.from_payload(data["switch"])

    def list_skills(
        self, tenant_uuid: UUID | str, *, user_uuid: UUID | str | None = None
    ) -> list[Skill]:
        """List a workspace's skills, or, with ``user_uuid``, one user's own.

        Disabled skills are included. Reads every page, 100 at a time, and
        stops after 50 pages.
        """
        path = _skills_path(tenant_uuid, user_uuid)
        skills: list[Skill] = []
        for page in range(_SKILLS_MAX_PAGES):
            data = self._partner_request(
                "GET",
                path,
                params={"limit": _SKILLS_PAGE_SIZE, "offset": page * _SKILLS_PAGE_SIZE},
            )
            listing = data.get("skills") or {}
            items = listing.get("items") or []
            skills.extend(Skill.from_payload(item) for item in items)
            total = int((listing.get("pagination") or {}).get("total", 0))
            if len(items) < _SKILLS_PAGE_SIZE or len(skills) >= total:
                break
        return skills

    def get_skill(
        self, tenant_uuid: UUID | str, skill_uuid: UUID | str, *, user_uuid: UUID | str | None = None
    ) -> Skill:
        """Read one skill. Another owner's is ``404 SKILL_NOT_FOUND``."""
        data = self._partner_request("GET", f"{_skills_path(tenant_uuid, user_uuid)}/{skill_uuid}")
        return Skill.from_payload(data["skill"])

    def create_skill(
        self,
        tenant_uuid: UUID | str,
        *,
        name: str,
        description: str,
        instructions: str,
        user_uuid: UUID | str | None = None,
        license: str | None = None,
        compatibility: str | None = None,
        metadata: dict[str, str] | None = None,
        allowed_tools: Sequence[str] = (),
        disallowed_tools: Sequence[str] = (),
        status: str = "active",
    ) -> Skill:
        """Create a skill with no supporting files, from its ``SKILL.md`` fields.

        A name the owner already has is ``409 SKILL_NAME_EXISTS``. A skill with
        files is imported whole: :meth:`import_skill`.
        """
        payload: dict[str, Any] = {
            "name": name,
            "description": description,
            "instructions": instructions,
            "metadata": dict(metadata or {}),
            "allowed_tools": list(allowed_tools),
            "disallowed_tools": list(disallowed_tools),
            "status": status,
        }
        if license is not None:
            payload["license"] = license
        if compatibility is not None:
            payload["compatibility"] = compatibility
        data = self._partner_request("POST", _skills_path(tenant_uuid, user_uuid), json=payload)
        return Skill.from_payload(data["skill"])

    def import_skill(
        self,
        tenant_uuid: UUID | str,
        contents: bytes,
        *,
        file_name: str = "skill.zip",
        user_uuid: UUID | str | None = None,
        status: str = "active",
    ) -> Skill:
        """Import a skill from its directory: a zip of the folder, or its ``SKILL.md`` alone.

        A name the owner already has is ``409 SKILL_NAME_EXISTS``: change one
        that exists with :meth:`replace_skill`.
        """
        data = self._partner_upload(
            "POST",
            f"{_skills_path(tenant_uuid, user_uuid)}/import",
            contents=contents,
            file_name=file_name,
            fields={"status": status},
        )
        return Skill.from_payload(data["skill"])

    def update_skill(
        self,
        tenant_uuid: UUID | str,
        skill_uuid: UUID | str,
        changes: dict[str, Any],
        *,
        user_uuid: UUID | str | None = None,
    ) -> Skill:
        """Change any of a skill's ``SKILL.md`` fields, or its status; its files stay.

        ``changes`` uses the request's own names (``name``, ``description``,
        ``instructions``, ``license``, ``compatibility``, ``metadata``,
        ``allowed_tools``, ``disallowed_tools``, ``status``); at least one.
        """
        unknown = sorted(set(changes) - set(_SKILL_FIELDS))
        if unknown:
            raise ValueError(f"update_skill() does not change {', '.join(unknown)}.")
        if not changes:
            raise ValueError("update_skill() needs at least one field to change.")
        data = self._partner_request(
            "PATCH", f"{_skills_path(tenant_uuid, user_uuid)}/{skill_uuid}", json=dict(changes)
        )
        return Skill.from_payload(data["skill"])

    def replace_skill(
        self,
        tenant_uuid: UUID | str,
        skill_uuid: UUID | str,
        contents: bytes,
        *,
        file_name: str = "skill.zip",
        user_uuid: UUID | str | None = None,
    ) -> Skill:
        """Replace a skill with an uploaded directory: its ``SKILL.md`` and every file.

        The skill keeps its uuid and status; a file the upload does not hold is
        removed. This is how a changed ``SKILL.md`` reaches the platform.
        """
        data = self._partner_upload(
            "PUT",
            f"{_skills_path(tenant_uuid, user_uuid)}/{skill_uuid}/archive",
            contents=contents,
            file_name=file_name,
            fields={},
        )
        return Skill.from_payload(data["skill"])

    def export_skill(
        self, tenant_uuid: UUID | str, skill_uuid: UUID | str, *, user_uuid: UUID | str | None = None
    ) -> bytes:
        """A skill's whole directory as a zip's bytes."""
        return self._partner_download(f"{_skills_path(tenant_uuid, user_uuid)}/{skill_uuid}/archive")

    def delete_skill(
        self, tenant_uuid: UUID | str, skill_uuid: UUID | str, *, user_uuid: UUID | str | None = None
    ) -> None:
        """Delete a skill and its files. To keep it but take it out of runs, disable it."""
        self._partner_request("DELETE", f"{_skills_path(tenant_uuid, user_uuid)}/{skill_uuid}")

    def create_identity_provider(
        self,
        *,
        application_uuid: UUID | str,
        name: str,
        issuer: str,
        jwks_path: str | None = None,
        jwks_url: str | None = None,
        allowed_audiences: Sequence[str],
        allowed_algorithms: Sequence[str] = _DEFAULT_ALLOWED_ALGORITHMS,
        token_max_age_seconds: int = _DEFAULT_TOKEN_MAX_AGE_SECONDS,
        require_email_verified: bool = False,
        allow_jit_users: bool = False,
        allow_jit_tenants: bool = False,
        claim_names: SubjectTokenClaimNames | None = None,
    ) -> IdentityProvider:
        """Register the partner's own issuer as a trusted identity provider.

        ``application_uuid`` names the application the provider belongs to: a
        token it signs logs users into that application's tenants only. An
        application may have several providers, and any of them logs in any of
        its users, so they must all sign the same tenant and user ids.

        ``jwks_path`` is where the platform fetches the issuer's keys: a path
        on the issuer's origin, under ``/.well-known/``. It defaults to
        ``/.well-known/jwks.json``, the platform's default and the path the
        SDK's JWKS document is meant to be served from; a
        :class:`~iocloud_sdk.federation.SubjectTokenIssuer`'s is its
        ``jwks_path``. Pass the same ``claim_names`` as the issuer that signs
        the tokens, so the two configurations cannot drift apart.

        ``jwks_url`` is deprecated: pass ``jwks_path``. It is still accepted,
        and only its path is sent, so it must be on the issuer's own origin
        and carry no query or fragment; anything else raises
        :class:`ValueError` before any request, as does passing both.

        ``allow_jit_tenants`` lets a login whose tenant claim names no tenant
        of the application create it, from the
        :class:`~iocloud_sdk.TenantProfile` passed to :meth:`federated_login`.
        It requires ``allow_jit_users``, since that tenant's users can only be
        created at login: the platform answers 422 to one without the other.
        """
        normalized_issuer = issuer.rstrip("/")
        if jwks_url is not None:
            warnings.warn(
                "create_identity_provider(jwks_url=...) is deprecated: pass"
                " jwks_path, the path on the issuer's origin, instead.",
                DeprecationWarning,
                stacklevel=2,
            )
        resolved_jwks_path = resolve_jwks_path(normalized_issuer, jwks_path, jwks_url)
        claims = claim_names or SubjectTokenClaimNames()
        data = self._partner_request(
            "POST",
            "/v1/partner/federation/providers",
            json={
                "application_uuid": str(application_uuid),
                "name": name,
                "issuer": normalized_issuer,
                "jwks_path": resolved_jwks_path,
                "allowed_audiences": list(allowed_audiences),
                "allowed_algorithms": list(allowed_algorithms),
                "token_max_age_seconds": token_max_age_seconds,
                "require_email_verified": require_email_verified,
                "user_claim": claims.user,
                "tenant_claim": claims.tenant,
                "email_claim": claims.email,
                "name_claim": claims.name,
                "allow_jit_users": allow_jit_users,
                "allow_jit_tenants": allow_jit_tenants,
            },
        )
        return IdentityProvider.from_payload(data["provider"])

    def list_identity_providers(self) -> list[IdentityProvider]:
        """List the identity providers registered by this partner."""
        data = self._partner_request("GET", "/v1/partner/federation/providers")
        return [
            IdentityProvider.from_payload(provider)
            for provider in data["providers"]
        ]

    def jwks(self) -> dict[str, list[dict[str, str]]]:
        """The public key set to publish at ``<issuer>/.well-known/jwks.json``.

        Return it straight from a route handler — this is the whole JWKS
        endpoint. The path is yours to choose, on the issuer's origin and
        under ``/.well-known/``; it only has to match the ``jwks_path``
        registered with the platform. Contains public key material only, and
        is safe to cache.
        """
        return self._require_token_issuer("jwks").jwks()

    def federation_details(self) -> dict[str, str]:
        """The issuer, audience, JWKS URL and path, and key id this client signs under.

        ``jwks_path`` is what to register with the platform; ``jwks_url`` is
        where to serve :meth:`jwks`.
        """
        token_issuer = self._require_token_issuer("federation_details")
        return {
            "issuer": token_issuer.issuer,
            "audience": token_issuer.audience,
            "jwks_url": token_issuer.jwks_url,
            "jwks_path": token_issuer.jwks_path,
            "kid": token_issuer.signing_key.kid,
        }

    def exchange_subject_token(self, *, subject_token: str) -> FederatedSession:
        """Exchange a partner-signed OIDC JWT for a platform session (RFC 8693).

        Needs no partner token: the subject token is the credential, and trust
        is decided by the identity provider its ``iss`` resolves to. Raises
        :class:`~iocloud_sdk.IOCloudTokenExchangeError` when the platform
        rejects the token.
        """
        if not subject_token.strip():
            raise ValueError("subject_token must not be empty")

        response = self._http.post(
            f"{self._base_url}/v1/federation/token",
            data={
                "grant_type": TOKEN_EXCHANGE_GRANT_TYPE,
                "subject_token": subject_token,
                "subject_token_type": JWT_TOKEN_TYPE,
            },
        )
        body = _json_object(response)
        if not response.is_success:
            raise IOCloudTokenExchangeError(
                status_code=response.status_code,
                error=str(body.get("error", "invalid_grant")),
                error_description=str(
                    body.get(
                        "error_description",
                        response.text or "The subject token was rejected.",
                    )
                ),
            )
        return FederatedSession.from_payload(body)

    def federated_login(
        self,
        *,
        subject: str,
        external_tenant_id: str | None = None,
        email: str | None = None,
        name: str | None = None,
        email_verified: bool = False,
        extra_claims: dict[str, Any] | None = None,
        tenant: TenantProfile | None = None,
    ) -> str:
        """Sign the subject token for a logged-in partner user, and send nothing.

        Return it to your frontend: the chat client fetches it from your
        backend and exchanges it at the platform's ``/v1/federation/token``
        itself, so the platform session never passes through your backend. A
        backend that wants the session anyway passes the token to
        :meth:`exchange_subject_token`. Requires a ``token_issuer`` on the
        client.

        ``tenant`` is the tenant to create if this is its first login, on a
        provider that allows just-in-time tenants; the exchange's
        ``tenant_created`` says whether that login created it.
        ``external_tenant_id`` may be left out when ``tenant`` carries one, and
        must equal it when both are given.
        """
        return self._require_token_issuer("federated_login").issue(
            subject=subject,
            external_tenant_id=external_tenant_id,
            email=email,
            name=name,
            email_verified=email_verified,
            extra_claims=extra_claims,
            tenant=tenant,
        )

    def create_tenant_credentials(
        self,
        *,
        tenant_uuid: UUID | str,
        name: str = "realestate-persona-sync",
    ) -> TenantCredential:
        """Issue a client_id/client_secret pair for a tenant owned by the partner.

        The ``client_secret`` is returned exactly once, at creation; the caller
        must persist it to issue tenant tokens later.
        """
        data = self._partner_request(
            "POST",
            f"/v1/partner/tenants/{tenant_uuid}/credentials",
            json={"name": name},
        )
        return TenantCredential.from_payload(data["credential"])

    def issue_tenant_token(
        self,
        *,
        client_id: str,
        client_secret: str,
        force_refresh: bool = False,
    ) -> TenantToken:
        """Exchange tenant client credentials for a tenant token and cache it."""
        cached = self._tenant_tokens.get(client_id)
        if not force_refresh and self._token_is_fresh(cached):
            assert cached is not None
            return cached

        data = self._request(
            "POST",
            "/v1/tenant/auth/token",
            json={"client_id": client_id, "client_secret": client_secret},
        )
        token = TenantToken.from_payload(data["token"])
        self._tenant_tokens[client_id] = token
        return token

    def set_user_persona(
        self,
        *,
        user_uuid: UUID | str,
        persona: str,
        tenant_client_id: str,
        tenant_client_secret: str,
    ) -> dict[str, Any]:
        """Persist a tenant user's onboarding persona via a tenant token.

        Uses the tenant credentials to obtain a tenant token, then PATCHes the
        user's persona. Refreshes the token once on a 401 before giving up.
        """
        path = f"/v1/tenant/users/{user_uuid}/persona"
        body = {"persona": persona}
        token = self.issue_tenant_token(
            client_id=tenant_client_id, client_secret=tenant_client_secret
        )
        try:
            return self._request(
                "PATCH",
                path,
                json=body,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )
        except IOCloudAuthenticationError:
            token = self.issue_tenant_token(
                client_id=tenant_client_id,
                client_secret=tenant_client_secret,
                force_refresh=True,
            )
            return self._request(
                "PATCH",
                path,
                json=body,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )

    def create_user(
        self,
        *,
        name: str,
        email: str,
        tenant_client_id: str,
        tenant_client_secret: str,
        external_id: str | None = None,
    ) -> User:
        """Create a user inside the tenant a tenant credential belongs to.

        ``external_id`` is your own id for the person — the value your subject
        tokens carry in the user claim (``sub`` by default) — and is how a
        federated login finds the user within the token's tenant. Pre-create
        users this way when the identity provider does not provision them just
        in time (``allow_jit_users=False``).

        The route is tenant-scoped, so the call authenticates with the
        credential from :meth:`create_tenant_credentials`, refreshing the
        tenant token once on a 401. The user starts ``pending``: activate it
        with :meth:`update_user_status` before it can log in.
        """
        payload: dict[str, Any] = {"name": name, "email": email}
        if external_id is not None:
            payload["external_id"] = external_id
        data = self._tenant_request(
            "POST",
            "/v1/tenant/users",
            json=payload,
            tenant_client_id=tenant_client_id,
            tenant_client_secret=tenant_client_secret,
        )
        return User.from_payload(data["user"])

    def update_user_status(
        self,
        *,
        user_uuid: UUID | str,
        status: str,
        tenant_client_id: str,
        tenant_client_secret: str,
    ) -> User:
        """Activate (``"active"``) or deactivate (``"deactivated"``) a user.

        Tenant-scoped like :meth:`create_user`, and authenticated the same
        way. A pending user cannot log in until this activates it.
        """
        data = self._tenant_request(
            "PATCH",
            f"/v1/tenant/users/{user_uuid}/status",
            json={"status": status},
            tenant_client_id=tenant_client_id,
            tenant_client_secret=tenant_client_secret,
        )
        return User.from_payload(data["user"])

    def _require_token_issuer(self, called_method: str) -> "SubjectTokenIssuer":
        """The configured token issuer, or a message naming what to configure.

        Federation is optional, so every federation entry point checks here
        rather than failing when the client is constructed.
        """
        if self._token_issuer is None:
            raise IOCloudFederationError(
                f"{called_method}() needs a token_issuer. Construct the client"
                " with token_issuer=SubjectTokenIssuer(...)."
            )
        return self._token_issuer

    def _partner_request(
        self,
        method: str,
        path: str,
        *,
        json: dict[str, Any] | None = None,
        params: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        token = self.issue_partner_token()
        try:
            return self._request(
                method,
                path,
                json=json,
                params=params,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )
        except IOCloudAuthenticationError:
            token = self.issue_partner_token(force_refresh=True)
            return self._request(
                method,
                path,
                json=json,
                params=params,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )

    def _tenant_request(
        self,
        method: str,
        path: str,
        *,
        json: dict[str, Any],
        tenant_client_id: str,
        tenant_client_secret: str,
    ) -> dict[str, Any]:
        """The tenant-token twin of :meth:`_partner_request`.

        Issues (or reuses) the tenant token for the credential and refreshes
        it once when the request is rejected with a 401.
        """
        token = self.issue_tenant_token(
            client_id=tenant_client_id, client_secret=tenant_client_secret
        )
        try:
            return self._request(
                method,
                path,
                json=json,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )
        except IOCloudAuthenticationError:
            token = self.issue_tenant_token(
                client_id=tenant_client_id,
                client_secret=tenant_client_secret,
                force_refresh=True,
            )
            return self._request(
                method,
                path,
                json=json,
                headers={"Authorization": f"Bearer {token.access_token}"},
            )

    def _request(
        self,
        method: str,
        path: str,
        *,
        json: dict[str, Any] | None = None,
        params: dict[str, Any] | None = None,
        headers: dict[str, str] | None = None,
    ) -> dict[str, Any]:
        response = self._http.request(
            method,
            f"{self._base_url}{path}",
            json=json,
            params=params,
            headers=headers,
        )
        return self._decoded(response)

    def _partner_upload(
        self,
        method: str,
        path: str,
        *,
        contents: bytes,
        file_name: str,
        fields: dict[str, str],
    ) -> dict[str, Any]:
        """A partner request that uploads one file as ``file``, refreshing the token once on a 401."""

        def send(access_token: str) -> dict[str, Any]:
            response = self._http.request(
                method,
                f"{self._base_url}{path}",
                files={"file": (file_name, contents)},
                data=fields,
                headers={"Authorization": f"Bearer {access_token}"},
            )
            return self._decoded(response)

        try:
            return send(self.issue_partner_token().access_token)
        except IOCloudAuthenticationError:
            return send(self.issue_partner_token(force_refresh=True).access_token)

    def _partner_download(self, path: str) -> bytes:
        """A partner ``GET`` that answers bytes (a skill's zip); an error raises as every request's does."""

        def send(access_token: str) -> bytes:
            response = self._http.request(
                "GET", f"{self._base_url}{path}", headers={"Authorization": f"Bearer {access_token}"}
            )
            if not response.is_success:
                self._decoded(response)
            return response.content

        try:
            return send(self.issue_partner_token().access_token)
        except IOCloudAuthenticationError:
            return send(self.issue_partner_token(force_refresh=True).access_token)

    @staticmethod
    def _decoded(response: httpx.Response) -> dict[str, Any]:
        """A response's ``data``, or the platform's error raised: a 401 as authentication, else an API error."""
        body = _json_object(response)

        if response.is_success:
            return body.get("data", body)

        error_type = (
            IOCloudAuthenticationError
            if response.status_code == 401
            else IOCloudAPIError
        )
        detail = body.get("error")
        detail = detail if isinstance(detail, dict) else {}
        reason = detail.get("reason")
        raise error_type(
            status_code=response.status_code,
            code=str(body.get("code", "IOCLOUD_API_ERROR")),
            message=str(body.get("message", response.text or "IOCloud API request failed.")),
            reason=reason if isinstance(reason, str) else None,
            fields=_error_fields(detail.get("fields")),
        )

    @staticmethod
    def _token_is_fresh(token: PartnerToken | TenantToken | None) -> bool:
        if token is None:
            return False
        expires_at = token.expires_at
        if expires_at.tzinfo is None:
            expires_at = expires_at.replace(tzinfo=timezone.utc)
        return expires_at > datetime.now(timezone.utc) + timedelta(seconds=30)


def _standing_context_path(
    tenant_uuid: UUID | str, user_uuid: UUID | str | None
) -> str:
    """The workspace family, or the personal one when a user is named."""
    if user_uuid is None:
        return f"/v1/partner/tenants/{tenant_uuid}/standing-context"
    return f"/v1/partner/tenants/{tenant_uuid}/users/{user_uuid}/standing-context"


def _skills_path(tenant_uuid: UUID | str, user_uuid: UUID | str | None) -> str:
    """The workspace's skills, or the user's own when a user is named."""
    if user_uuid is None:
        return f"/v1/partner/tenants/{tenant_uuid}/skills"
    return f"/v1/partner/tenants/{tenant_uuid}/users/{user_uuid}/skills"


def _switch_path(tenant_uuid: UUID | str, user_uuid: UUID | str, kind: str, target: str) -> str:
    """One switch's path, the target encoded a segment at a time (a server's skill may hold ``/``)."""
    if kind not in SWITCH_KINDS:
        raise ValueError(f"kind must be one of {', '.join(SWITCH_KINDS)}.")
    encoded = "/".join(quote(segment, safe="") for segment in target.strip().split("/"))
    return f"/v1/partner/tenants/{tenant_uuid}/users/{user_uuid}/switches/{kind}/{encoded}"


def _iso_date(value: date | str) -> str:
    """A calendar day as the platform takes it, ``YYYY-MM-DD``."""
    if isinstance(value, datetime):
        # A datetime is a date too, but its isoformat() carries the time.
        raise TypeError("expires_on is a calendar day: pass a date, not a datetime")
    return value if isinstance(value, str) else value.isoformat()


def _error_fields(value: Any) -> dict[str, list[str]]:
    """A validation error's ``error.fields``: each field path and its messages."""
    if not isinstance(value, dict):
        return {}
    return {
        str(field): (
            [str(message) for message in messages]
            if isinstance(messages, list)
            else [str(messages)]
        )
        for field, messages in value.items()
    }


def _json_object(response: httpx.Response) -> dict[str, Any]:
    """Decode a response body, tolerating empty or non-object payloads."""
    try:
        body = response.json()
    except ValueError:
        return {}
    return body if isinstance(body, dict) else {}
