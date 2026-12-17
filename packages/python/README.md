# IOCloud Python SDK

> **Not on PyPI yet.** `iocloud-sdk` has never been published — no `python-v*`
> tag has been pushed — so the command below will not resolve. Until the first
> release, install from a checkout with the editable command further down. See
> [Releases](../../README.md#releases).

Install the published dependency:

```bash
pip install iocloud-sdk
```

During local development:

```bash
pip install -e ./packages/python
```

## Partner usage

```python
from uuid import UUID

from iocloud_sdk import IOCloudClient

with IOCloudClient(
    client_id="partner-client-id",
    client_secret="partner-client-secret",
    base_url="https://api.example.com",
) as client:
    token = client.issue_partner_token()

    tenant = client.create_tenant(
        application_uuid=UUID("11111111-1111-1111-1111-111111111111"),
        name="Acme workspace",
        contact_email="ops@acme.example",  # optional
        external_id="acme-external-id",  # optional: see below
    )
```

The platform generates the tenant's slug from its name and returns it as
`tenant.slug` (`acme-workspace-5d3c1a7e`, say), so `create_tenant` takes
none; passing `slug=` raises `TypeError`. `tenant.contact_email` is `None`
for a tenant created without one.

Partner tokens are issued lazily and cached until shortly before expiration.
An authenticated request that returns `401` triggers one token refresh and retry.

## A tenant's external id

`external_id` is your own id for the organisation — the value your subject
tokens carry in the tenant claim — and is what a federated login resolves to,
within the identity provider's application. Set it at creation, as above, or
later; `None` clears it, which stops federated logins into the tenant:

```python
tenant = client.set_tenant_external_id(
    tenant_uuid=tenant.uuid,
    external_id="customer-42",
)

client.set_tenant_external_id(tenant_uuid=tenant.uuid, external_id=None)
```

The id is unique within the application: one another tenant already holds is
refused with an `IOCloudAPIError` whose `code` is `TENANT_EXTERNAL_ID_TAKEN`.

The SDK raises `IOCloudAuthenticationError` for rejected bearer/client
credentials and `IOCloudAPIError` for all other non-success API responses.

## Updating a user's persona

After onboarding, push a user's resolved persona onto the mapped tenant's
federated user. The tenant-scoped persona endpoint needs a tenant token, so the
partner first provisions a tenant credential (once), then the SDK issues and
caches a tenant token per `client_id`:

```python
credential = client.create_tenant_credentials(tenant_uuid=tenant.uuid)

client.set_user_persona(
    user_uuid="the-ai-ecosystem-user-uuid",
    persona="DRIVER AND/OR GUARDIAN",
    tenant_client_id=credential.client_id,
    tenant_client_secret=credential.client_secret,
)
```

`client_secret` is returned only once, at creation — persist it to reuse for
later persona updates. `set_user_persona` refreshes the tenant token once and
retries on a `401`.

## Standing context

Standing context is the short instructions and memories the assistant is told
in every conversation: a workspace's, which every user of the tenant gets, and
one user's personal entries, on top of them. Leave `user_uuid` out to manage
the workspace's; pass it to manage that user's. All five calls use the partner
token:

```python
from datetime import date

from iocloud_sdk import IOCloudAPIError

entry = client.create_standing_entry(
    tenant.uuid,
    kind="instruction",                 # or "memory"
    body="Answer in formal German.",
    expires_on=date(2026, 12, 31),      # optional: the last day it applies, UTC
)
note = client.create_standing_entry(
    tenant.uuid, user_uuid=user.uuid, kind="memory", body="Manages the Hamburg site."
)

entries = client.list_standing_entries(tenant.uuid)   # every page, oldest first
mine = client.list_standing_entries(tenant.uuid, user_uuid=user.uuid, include_retired=True)
entry = client.get_standing_entry(tenant.uuid, entry.uuid)

client.update_standing_entry(tenant.uuid, entry.uuid, body="Answer in formal English.")
client.update_standing_entry(tenant.uuid, entry.uuid, expires_on=None)    # never expires
client.update_standing_entry(tenant.uuid, entry.uuid, status="retired")   # kept, not told
client.delete_standing_entry(tenant.uuid, note.uuid, user_uuid=user.uuid)
```

`update_standing_entry` changes only what you pass: leave `expires_on` out to
keep the expiry, pass `expires_on=None` to clear it, or a `date` (or
`"YYYY-MM-DD"`) to set it; a `datetime` raises `TypeError`. `body=None` and
`status=None` leave those unchanged too.

Each result is a `StandingEntry`: `uuid`, `scope` (`"tenant"` or `"user"`),
`kind`, `body`, `status` (`"active"` or `"retired"`, with `is_active`),
`expires_on` (a `date`, or `None`), `expired`, `source` (`"agent"` when the
assistant saved it, `"api"` otherwise), `source_job_uuid`, `created_at` and
`updated_at`. A listing includes expired entries, flagged `expired`, and
retired ones only with `include_retired=True`; it reads 100 entries a request
and stops after 50 pages.

The platform enforces its limits for each owner — its active, unexpired
instructions together at most 4,000 characters, one memory at most 300, at most
50 active, unexpired memories — and refuses with an `IOCloudAPIError` whose
`reason` says why:

```python
try:
    client.create_standing_entry(tenant.uuid, kind="memory", body=text)
except IOCloudAPIError as error:
    error.code     # "STANDING_CONTEXT_FULL" (409) or "STANDING_ENTRY_INVALID" (422), …
    error.reason   # e.g. "STANDING_ENTRY_TOO_LONG"; None when the response has none
    error.fields   # a VALIDATION_ERROR's invalid fields; empty otherwise
```

`STANDING_ENTRY_INVALID`'s reason is one of `STANDING_ENTRY_EMPTY`,
`STANDING_ENTRY_TOO_LONG`, `STANDING_ENTRY_INVALID_EXPIRY` and
`STANDING_ENTRY_NO_CHANGES`. A `404` is `STANDING_ENTRY_NOT_FOUND`,
`TENANT_NOT_FOUND` (not one of your tenants) or `USER_NOT_FOUND` (not a user of
that tenant). See [Standing context](../../README.md#standing-context).

## Skills, switches and what a user's chat can reach

A skill is an Agent Skills directory the platform stores: a workspace's, which
every run of the tenant's users sees, or one user's own. Leave `user_uuid` out
for the workspace's; pass it for that user's. A user's backend settings page can
also switch MCP servers, tools and skills off for that user:

```python
capabilities = client.list_capabilities(tenant.uuid, user.uuid)
picker = capabilities.invocable_skills()          # what a "/" picker offers

client.switch_off(tenant.uuid, user.uuid, kind="skill", target="crm:refunds")
client.switch_on(tenant.uuid, user.uuid, kind="skill", target="crm:refunds")

skill = client.import_skill(tenant.uuid, zip_bytes, file_name="report.zip", user_uuid=user.uuid)
client.update_skill(tenant.uuid, skill.uuid, {"status": "disabled"}, user_uuid=user.uuid)
client.replace_skill(tenant.uuid, skill.uuid, new_zip_bytes, user_uuid=user.uuid)
zip_bytes = client.export_skill(tenant.uuid, skill.uuid, user_uuid=user.uuid)
client.delete_skill(tenant.uuid, skill.uuid, user_uuid=user.uuid)
```

`kind` is one of `SWITCH_KINDS`; another raises `ValueError` before any
request. `update_skill` takes the request's own field names and raises
`ValueError` for none or for one it does not know. See
[Skills, switches and what a user's chat can reach](../../README.md#skills-switches-and-what-a-users-chat-can-reach).

## Federation: signing your users into IOCloud

Federating means your application acts as a small OIDC issuer — it signs a
short-lived JWT for each user who logs in, and publishes the matching public key
so IOCloud can verify it. The SDK owns the keypair, the JWKS document, the token,
and the RFC 8693 exchange.

Signing needs the optional extra:

```bash
pip install "iocloud-sdk[federation]"
```

### Generate and persist a keypair

```python
from iocloud_sdk.federation import FederationSigningKey

signing_key = FederationSigningKey.generate()

# Store this as a secret; reload it on boot so the published kid stays stable.
open("federation-private-key.pem", "w").write(signing_key.private_key_pem)

signing_key.kid       # RFC 7638 thumbprint, derived from the key itself
signing_key.jwks()    # serve this at <issuer>/.well-known/jwks.json
```

The key id is derived from the key, not random, so a reloaded key keeps its `kid`
and a published JWKS always matches the tokens you sign.

### Publish the JWKS from your own route

`signing_key.jwks()` — or `client.jwks()` once a token issuer is configured —
returns the document. Route it on the issuer's origin, under `/.well-known/`;
the path only has to match the `jwks_path` you register. With FastAPI:

```python
@app.get("/.well-known/jwks.json")
def jwks() -> dict:
    return client.jwks()
```

```jsonc
{
  "keys": [
    {"kty": "RSA", "use": "sig", "alg": "RS256", "kid": "Z8uGuex…", "n": "vFj4…", "e": "AQAB"}
  ]
}
```

Public key material only — safe to serve publicly and to cache.
`client.federation_details()` returns the `issuer`, `audience`, `jwks_url` (where
to serve it), `jwks_path` (what to register), and `kid` in use.

### Register the issuer, once

```python
from iocloud_sdk import IOCloudClient
from iocloud_sdk.federation import SubjectTokenIssuer

token_issuer = SubjectTokenIssuer(
    signing_key=signing_key,
    issuer="https://portal.acme.example",
    audience="ai-ecosystem",
    token_ttl_seconds=300,
)

client = IOCloudClient(
    client_id="partner-client-id",
    client_secret="partner-client-secret",
    base_url="https://api.example.com",
    token_issuer=token_issuer,
)

provider = client.create_identity_provider(
    application_uuid=UUID("11111111-1111-1111-1111-111111111111"),
    name="Acme Portal",
    issuer=token_issuer.issuer,
    allowed_audiences=[token_issuer.audience],
    jwks_path=token_issuer.jwks_path,
    require_email_verified=True,
    allow_jit_users=True,
    claim_names=token_issuer.claim_names,
)

# Give a tenant of that application the organisation id your tokens carry.
# Without it, logins fail with `invalid_target`.
client.set_tenant_external_id(tenant_uuid=tenant.uuid, external_id="acme-tenant-1")
```

The provider belongs to that application: a token it signs logs users into the
application's tenants only. An application may have several providers, and any
of them logs in any of its users, so they must all sign the same tenant and user
ids.

Passing the issuer's own `jwks_path` and `claim_names` is what keeps the
registration and the tokens you sign from drifting apart. IOCloud fetches the
keys from the issuer's origin plus `jwks_path` — a path under `/.well-known/`,
`/.well-known/jwks.json` when omitted — and from nowhere else.

`jwks_url=` is deprecated, with a `DeprecationWarning`: the SDK sends only its
path, so it must be on the issuer's own origin and carry no query or fragment,
or `create_identity_provider` raises `ValueError` before any request.

`list_identity_providers()` reads back what IOCloud has stored: each provider's
`issuer_origin` and `jwks_path`, and its `jwks_url`, derived from the two. Pass
`allow_jit_tenants=True` as well to create tenants at their first login
(see below).

### Give your frontend a subject token

Your frontend's chat client asks your backend for a subject token, through the
callback you pass it, and exchanges the token with IOCloud itself. The endpoint
it calls sits behind your own login and returns what this call signs:

```python
subject_token = client.federated_login(
    subject=user.id,                 # stable and never reused
    external_tenant_id=user.tenant_id,
    email=user.email,
    name=user.name,
    email_verified=True,
)
# Respond with {"subject_token": subject_token}.
```

`federated_login` signs the subject token with your private key and returns it;
it sends nothing. The chat client exchanges it (RFC 8693):

```js
const response = await fetch(`${iocloudBaseUrl}/v1/federation/token`, {
  method: "POST",
  body: new URLSearchParams({
    grant_type: "urn:ietf:params:oauth:grant-type:token-exchange",
    subject_token: subjectToken,
    subject_token_type: "urn:ietf:params:oauth:token-type:jwt",
  }),
});
const session = await response.json();
session.access_token;   // opaque platform token — Authorization: Bearer …
session.user_uuid;      // the IOCloud user this session belongs to
session.tenant_uuid;    // and its tenant
session.expires_in;     // no refresh tokens: fetch a new subject token and exchange it
```

The platform session never passes through your backend. A subject token is
short-lived and exchanged once, so the chat client asks your endpoint for a new
one each time it needs a session rather than keeping one. A backend that wants
the session itself calls `exchange_subject_token(subject_token=...)`, which
returns it as a `FederatedSession`; that is also how to exchange a token
signed elsewhere.

`subject` is the identity key IOCloud stores — the user's `external_id` within
its tenant. It must be stable across logins and never reused for a different
person — an email change at your end must not change it.

A rejected exchange answers `400` with an RFC 6749 body, `error` and
`error_description`; `exchange_subject_token` raises it as
`IOCloudTokenExchangeError`:

| `error` | Cause |
| --- | --- |
| `invalid_grant` | Unknown or disabled issuer, signature does not verify against the published JWKS, wrong audience, token expired or replayed, missing claims, unverified email where required, a subject no user of the tenant has as its `external_id` with JIT provisioning off, a user that is not active — a pre-created user is `pending` until activated — or a malformed `tenant_profile` when the tenant must be created. |
| `invalid_target` | No tenant of the provider's application has the tenant claim as its `external_id` and this login may not create one, that tenant is not active, the profile's `plan_code` names none of your tenant plans, or, rarely, the tenant could not be created. |

`IOCloudFederationError` signals local misconfiguration — no signing key, an
unreadable PEM — before any request is made.

### Federation with just-in-time provisioning off

With `allow_jit_users=False`, a login reaches only a user that already exists.
Create each one with the `sub` your tokens will carry as its `external_id`, then
activate it — a user created this way starts `pending`. The user endpoints are
tenant-scoped, so these calls take a tenant credential instead of the partner
token, and refresh the tenant token once on a `401`:

```python
# The secret is returned once, at creation: persist it for later user calls.
credential = client.create_tenant_credentials(tenant_uuid=tenant.uuid)

user = client.create_user(
    name="Dana Okafor",
    email="dana.okafor@acme.example",
    external_id="acme-user-1001",       # the `sub` your tokens carry
    tenant_client_id=credential.client_id,
    tenant_client_secret=credential.client_secret,
)
user.status                             # "pending"

client.update_user_status(
    user_uuid=user.uuid,
    status="active",
    tenant_client_id=credential.client_id,
    tenant_client_secret=credential.client_secret,
)

subject_token = client.federated_login(
    subject="acme-user-1001", external_tenant_id="acme-tenant-1"
)
```

An `external_id` another user of the tenant already holds is refused with
`USER_EXTERNAL_ID_TAKEN`. `update_user_status(..., status="deactivated")` stops
a user's logins without deleting it.

### Creating the tenant at its first login

With `allow_jit_tenants=True` — which requires `allow_jit_users=True`, or the
platform answers `422` — a login whose tenant claim names no tenant of the
provider's application creates that tenant from the `TenantProfile` you pass as
`tenant`: the external id, name and optional contact email `create_tenant`
takes, plus an optional plan (below). The external id is the login's tenant
claim, and becomes the tenant's `external_id`; the login's user is created
just in time in it, so the login needs `email`:

```python
from iocloud_sdk import TenantProfile

subject_token = client.federated_login(
    subject="acme-user-1001",
    email="dana.okafor@acme.example",
    tenant=TenantProfile(
        external_tenant_id="acme-tenant-1",
        name="Acme Ltd",
        contact_email="ops@acme.example",
    ),
)
```

A tenant created without a plan has none, so it draws on your credits uncapped
until you subscribe it with `subscribe_tenant`. The exchange that creates it
answers `tenant_created: true`, but your chat client receives that answer, not
your backend. So name one of your tenant plans by its code instead, and the
login creates the tenant on that plan, with nothing to subscribe afterwards:

```python
subject_token = client.federated_login(
    subject="acme-user-1001",
    email="dana.okafor@acme.example",
    tenant=TenantProfile(
        external_tenant_id="acme-tenant-1", name="Acme Ltd", plan_code="growth"
    ),
)
```

The tenant is then subscribed to that plan, on a monthly billing cycle and
active at once, as `subscribe_tenant` leaves it by default, with its cap and
the cap of the login's user provisioned from the plan, all in the same
transaction as the tenant: it exists on its plan or not at all. The code is
matched exactly, case included, against
the `plan_code` you set on the plan in the Admin Dashboard, which
`list_tenant_plans()` returns as `plan.plan_code` (`None` for a plan without
one). A code none of your plans has refuses the login with `invalid_target`
and creates nothing.

The profile's `external_tenant_id` is sent once, as the tenant claim, so
`federated_login` needs no `external_tenant_id` of its own; pass both and they
must be the same id, or the SDK refuses the login before signing, since the
platform finds and creates the tenant by the claim alone. The rest is signed
as the subject token's `tenant_profile` claim, under that name whatever
`claim_names` say, and `extra_claims` can neither set nor override it. Leave
out `contact_email` and `plan_code` and the claim carries the name alone. The profile creates a tenant and never updates one: once the tenant
exists it is ignored, so passing it on every login is harmless, and it never
changes an existing tenant's plan. The SDK refuses an empty name, or an empty
contact email, plan code or external tenant id when one is given, with
`IOCloudFederationError`
before signing; the platform judges the rest and answers a malformed profile
with `invalid_grant`.

The exchange's `tenant_created` is true only for the login that created the
tenant; `exchange_subject_token` reads it as `session.tenant_created`. A
platform that predates just-in-time tenants sends neither `tenant_uuid` nor
`tenant_created`, so they read as `None` and `False` — and a provider's
`allow_jit_tenants` as `False`.

### Rotating keys

Publish both keys while tokens signed by the old one are still in flight;
verifiers select by `kid`:

```python
from iocloud_sdk.federation import build_jwks

build_jwks(current_key, retiring_key)
```
