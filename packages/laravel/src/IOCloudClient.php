<?php

namespace IOCloud\Laravel;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use IOCloud\Laravel\Data\Capabilities;
use IOCloud\Laravel\Data\CapabilitySwitch;
use IOCloud\Laravel\Data\FederatedSession;
use IOCloud\Laravel\Data\IdentityProvider;
use IOCloud\Laravel\Data\PartnerToken;
use IOCloud\Laravel\Data\PlanSubscription;
use IOCloud\Laravel\Data\Skill;
use IOCloud\Laravel\Data\StandingEntry;
use IOCloud\Laravel\Data\SubjectTokenClaimNames;
use IOCloud\Laravel\Data\Tenant;
use IOCloud\Laravel\Data\TenantCredential;
use IOCloud\Laravel\Data\TenantPlan;
use IOCloud\Laravel\Data\TenantProfile;
use IOCloud\Laravel\Data\TenantSubscription;
use IOCloud\Laravel\Data\TenantToken;
use IOCloud\Laravel\Data\TenantTopup;
use IOCloud\Laravel\Data\TopupPackage;
use IOCloud\Laravel\Data\TopupPurchase;
use IOCloud\Laravel\Data\User;
use IOCloud\Laravel\Exceptions\IOCloudAPIException;
use IOCloud\Laravel\Exceptions\IOCloudAuthenticationException;
use IOCloud\Laravel\Exceptions\IOCloudConfigurationException;
use IOCloud\Laravel\Exceptions\IOCloudFederationException;
use IOCloud\Laravel\Exceptions\IOCloudTokenExchangeException;
use IOCloud\Laravel\Federation\JwksLocation;
use IOCloud\Laravel\Federation\SubjectTokenIssuer;
use InvalidArgumentException;

final class IOCloudClient
{
    /** RFC 8693 / RFC 7519 URNs identifying the exchange grant and token types. */
    public const TOKEN_EXCHANGE_GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:token-exchange';

    public const JWT_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:jwt';

    private const DEFAULT_ALLOWED_ALGORITHMS = ['RS256'];

    private const DEFAULT_TOKEN_MAX_AGE_SECONDS = 900;

    // listStandingEntries() reads the platform's largest page until the listing
    // ends. The cap only stops a runaway loop: one owner has at most ~50 active
    // memories, so 50 pages of 100 leaves room for years of retired entries.
    private const STANDING_ENTRIES_PAGE_SIZE = 100;

    private const STANDING_ENTRIES_MAX_PAGES = 50;

    // listSkills() reads the platform's largest page the same way.
    private const SKILLS_PAGE_SIZE = 100;

    private const SKILLS_MAX_PAGES = 50;

    /** What a user can switch off for themselves: {@see switchOff()}. */
    public const SWITCH_KINDS = ['mcp_server', 'tool', 'skill'];

    private ?PartnerToken $partnerToken = null;

    /** @var array<string, TenantToken> */
    private array $tenantTokens = [];

    /**
     * `$tokenIssuer` is only needed for {@see federatedLogin()}; supply it and the
     * endpoint your frontend fetches its subject token from becomes a single call.
     *
     * The partner client credentials are checked when they are first used rather
     * than here: publishing a JWKS and exchanging a subject token need no partner
     * token, so federation works before those credentials are configured.
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $baseUrl,
        private readonly float $timeout = 30.0,
        private readonly ?SubjectTokenIssuer $tokenIssuer = null,
    ) {
        $this->assertNotEmpty($baseUrl, 'baseUrl');
    }

    public function issuePartnerToken(bool $forceRefresh = false): PartnerToken
    {
        $this->assertPartnerCredentialsConfigured();

        if (! $forceRefresh && $this->tokenIsFresh($this->partnerToken)) {
            return $this->partnerToken;
        }

        $data = $this->request('POST', '/v1/partner/auth/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);

        return $this->partnerToken = PartnerToken::fromPayload($this->array($data['token']));
    }

    /**
     * Create a tenant (space) inside an application owned by the partner.
     *
     * The platform generates the tenant's slug from `$name` and returns it as
     * `slug` on the tenant. `$contactEmail` is optional: null leaves it out.
     *
     * `$externalId` is your own id for the organisation — the value your subject
     * tokens carry in the tenant claim — and must be unique within the
     * application. Omit it for a tenant nobody logs into yet and set it later
     * with {@see setTenantExternalId()}.
     *
     * `$slug` is deprecated and exists only to refuse. SDK 0.5.0 took a slug
     * third, so without this slot a positional call written for it would
     * silently send its slug as the contact email and its email as the external
     * id. It is never sent, any value throws, and it goes in 1.0.
     *
     * @param string|null $slug Deprecated since 0.6.0: always null.
     */
    public function createTenant(
        string $applicationUuid,
        string $name,
        ?string $slug = null,
        ?string $contactEmail = null,
        ?string $externalId = null,
    ): Tenant {
        if ($slug !== null) {
            throw new InvalidArgumentException(
                'createTenant() takes no slug: the platform generates tenant slugs since'
                .' SDK 0.6.0. Remove the slug argument, and pass the contact email and'
                .' external id by name (contactEmail:, externalId:).'
            );
        }

        $payload = ['name' => $name];
        if ($contactEmail !== null) {
            $payload['contact_email'] = $contactEmail;
        }
        if ($externalId !== null) {
            $payload['external_id'] = $externalId;
        }

        $data = $this->partnerRequest(
            'POST',
            "/v1/partner/applications/{$applicationUuid}/tenants",
            $payload,
        );

        return Tenant::fromPayload($this->array($data['tenant']));
    }

    /**
     * Set, change or clear the id your subject tokens carry for a tenant.
     *
     * A federated login resolves its tenant claim to the tenant of the identity
     * provider's application whose `external_id` equals it, so this is what
     * makes a tenant reachable. The id is unique within the application, and
     * every provider of that application must sign the same one. Null clears
     * it, which stops federated logins into the tenant.
     */
    public function setTenantExternalId(string $tenantUuid, ?string $externalId): Tenant
    {
        $data = $this->partnerRequest(
            'PATCH',
            "/v1/partner/tenants/{$tenantUuid}/external-id",
            ['external_id' => $externalId],
        );

        return Tenant::fromPayload($this->array($data['tenant']));
    }

    /**
     * List the tenant plans this partner offers.
     *
     * @return list<TenantPlan>
     */
    public function listTenantPlans(int $page = 1, int $limit = 25): array
    {
        $data = $this->partnerRequest(
            'GET',
            "/v1/partner/plans/tenant?page={$page}&limit={$limit}",
            null,
        );

        $plans = [];
        foreach ((array) ($data['list'] ?? []) as $plan) {
            $plans[] = TenantPlan::fromPayload((array) $plan);
        }

        return $plans;
    }

    /**
     * Put one of the partner's tenants on one of the partner's plans.
     *
     * Tenants are the partner's clients and never pay this platform, so the
     * partner owns both halves of the flow. With `$activateNow` (the default)
     * the subscription is created AND activated in one call: the billing window
     * opens and the tenant's balance is provisioned as child-cap rows — the
     * tenant's own cap from the plan's `credits`, plus one per active user from
     * `user_credits_cap`.
     *
     * Pass `$activateNow = false` to record the intent first (status
     * `pending_payment`) and call {@see activateTenantSubscription()} once the
     * client has actually paid. `$reference` is free text kept in the
     * platform's audit trail (invoice number, "included in retainer").
     */
    public function subscribeTenant(
        string $tenantUuid,
        string $planUuid,
        string $billingCycle = 'monthly',
        bool $activateNow = true,
        ?string $reference = null,
    ): TenantSubscription {
        $data = $this->partnerRequest(
            'POST',
            '/v1/partner/plans/tenant/subscriptions',
            [
                'tenant_uuid' => $tenantUuid,
                'plan_uuid' => $planUuid,
                'billing_cycle' => $billingCycle,
                'activate_now' => $activateNow,
                'reference' => $reference,
            ],
        );

        return TenantSubscription::fromPayload($data);
    }

    /**
     * Activate a pending tenant subscription and provision its balance.
     *
     * Call this after collecting payment from the tenant in your own billing
     * system. Idempotent: activating an already-active subscription returns it
     * unchanged with `provisioned` null.
     */
    public function activateTenantSubscription(
        string $subscriptionUuid,
        ?string $reference = null,
    ): TenantSubscription {
        $data = $this->partnerRequest(
            'POST',
            "/v1/partner/plans/tenant/subscriptions/{$subscriptionUuid}/activate",
            ['reference' => $reference],
        );

        return TenantSubscription::fromPayload($data);
    }

    /**
     * List every subscription held by this partner's tenants.
     *
     * @return list<PlanSubscription>
     */
    public function listTenantSubscriptions(): array
    {
        $data = $this->partnerRequest(
            'GET',
            '/v1/partner/plans/tenant/subscriptions',
            null,
        );

        $subscriptions = [];
        foreach ((array) ($data['subscriptions'] ?? []) as $subscription) {
            $subscriptions[] = PlanSubscription::fromPayload((array) $subscription);
        }

        return $subscriptions;
    }

    /**
     * List the top-up packages this partner offers its tenants.
     *
     * These are the packages you authored. What the *platform* sells you is a
     * separate catalogue, reached through the dashboard.
     *
     * @return list<TopupPackage>
     */
    public function listTopupPackages(int $page = 1, int $limit = 25): array
    {
        $data = $this->partnerRequest(
            'GET',
            "/v1/partner/topup-packages?page={$page}&limit={$limit}",
            null,
        );

        $packages = [];
        foreach ((array) ($data['list'] ?? []) as $package) {
            $packages[] = TopupPackage::fromPayload((array) $package);
        }

        return $packages;
    }

    /**
     * Create a credit bundle your tenants can buy.
     *
     * `$planUuids` names your own tenant plans and is what lets two plans carry
     * different offers: a package scoped to Bronze is invisible to a tenant on
     * Silver. Pass none to offer it to every tenant. `$validityDays` is how
     * long the purchased credits stay spendable; null means they never expire.
     *
     * @param list<string> $planUuids
     */
    public function createTopupPackage(
        string $name,
        int $credits,
        int $priceCents,
        ?int $validityDays = null,
        array $planUuids = [],
    ): TopupPackage {
        $data = $this->partnerRequest(
            'POST',
            '/v1/partner/topup-packages',
            [
                'name' => $name,
                'credits' => $credits,
                'price_cents' => $priceCents,
                'validity_days' => $validityDays,
                'plan_uuids' => $planUuids,
            ],
        );

        return TopupPackage::fromPayload((array) $data['package']);
    }

    /**
     * Update one of your packages. Null fields are left unchanged.
     *
     * Editing changes what the package sells next, never what it already sold:
     * existing purchases keep the credits snapshotted at purchase time.
     * `$status = 'inactive'` withdraws it from the catalogue.
     *
     * `$planUuids = null` keeps the current scoping; `[]` clears it, putting
     * the package back on offer to every tenant.
     *
     * @param list<string>|null $planUuids
     */
    public function updateTopupPackage(
        string $packageUuid,
        ?string $name = null,
        ?int $credits = null,
        ?int $priceCents = null,
        ?int $validityDays = null,
        ?string $status = null,
        ?array $planUuids = null,
    ): TopupPackage {
        $body = array_filter(
            [
                'name' => $name,
                'credits' => $credits,
                'price_cents' => $priceCents,
                'validity_days' => $validityDays,
                'status' => $status,
            ],
            static fn ($value) => $value !== null,
        );
        if ($planUuids !== null) {
            $body['plan_uuids'] = $planUuids;
        }

        $data = $this->partnerRequest(
            'PATCH',
            "/v1/partner/topup-packages/{$packageUuid}",
            $body,
        );

        return TopupPackage::fromPayload((array) $data['package']);
    }

    /**
     * Sell one of your tenants a top-up.
     *
     * Same shape as {@see subscribeTenant()}, and for the same reason: tenants
     * are your clients and never pay this platform, so you own both halves.
     * With `$activateNow` (the default) the credits are spendable when this
     * returns — a top-up credit pool owned by the tenant, drawn on before your
     * own balance.
     *
     * Pass `$activateNow = false` to record the purchase first (status
     * `pending`) and call {@see activateTenantTopup()} once the client has
     * paid. The package must be one that tenant is actually offered, so a
     * plan-scoped package cannot be granted to a tenant on the wrong plan.
     */
    public function grantTenantTopup(
        string $tenantUuid,
        string $packageUuid,
        bool $activateNow = true,
        ?string $reference = null,
    ): TenantTopup {
        $data = $this->partnerRequest(
            'POST',
            '/v1/partner/topups/tenant/purchases',
            [
                'tenant_uuid' => $tenantUuid,
                'package_uuid' => $packageUuid,
                'activate_now' => $activateNow,
                'reference' => $reference,
            ],
        );

        return TenantTopup::fromPayload($data);
    }

    /**
     * Activate a pending tenant top-up and provision its credit pool.
     *
     * Call this after collecting payment in your own billing system.
     * Idempotent: activating an already-active purchase returns it unchanged
     * with `provisioned` null, so a retry never grants the credits twice.
     */
    public function activateTenantTopup(
        string $transactionUuid,
        ?string $reference = null,
    ): TenantTopup {
        $data = $this->partnerRequest(
            'POST',
            "/v1/partner/topups/tenant/purchases/{$transactionUuid}/activate",
            ['reference' => $reference],
        );

        return TenantTopup::fromPayload($data);
    }

    /**
     * List every top-up bought by one of this partner's tenants.
     *
     * @return list<TopupPurchase>
     */
    public function listTenantTopups(): array
    {
        $data = $this->partnerRequest(
            'GET',
            '/v1/partner/topups/tenant/purchases',
            null,
        );

        $purchases = [];
        foreach ((array) ($data['purchases'] ?? []) as $purchase) {
            $purchases[] = TopupPurchase::fromPayload((array) $purchase);
        }

        return $purchases;
    }

    /**
     * List a workspace's standing entries, or one user's.
     *
     * Without `$userUuid` these are the tenant's own entries, told to every one
     * of its users; with it, that user's personal entries. Oldest first.
     * Expired entries are included, flagged `expired`; retired ones only with
     * `$includeRetired = true`.
     *
     * Reads every page, 100 entries at a time, and stops after 50 pages (5,000
     * entries) whatever the platform reports beyond them.
     *
     * @return list<StandingEntry>
     */
    public function listStandingEntries(
        string $tenantUuid,
        ?string $userUuid = null,
        bool $includeRetired = false,
    ): array {
        $path = $this->standingContextPath($tenantUuid, $userUuid);
        $retired = $includeRetired ? 'true' : 'false';
        $pageSize = self::STANDING_ENTRIES_PAGE_SIZE;

        $entries = [];
        for ($page = 0; $page < self::STANDING_ENTRIES_MAX_PAGES; $page++) {
            $offset = $page * $pageSize;
            $data = $this->partnerRequest(
                'GET',
                "{$path}?include_retired={$retired}&limit={$pageSize}&offset={$offset}",
                null,
            );

            $listing = (array) ($data['entries'] ?? []);
            $items = (array) ($listing['items'] ?? []);
            foreach ($items as $item) {
                $entries[] = StandingEntry::fromPayload((array) $item);
            }

            $total = (int) (((array) ($listing['pagination'] ?? []))['total'] ?? 0);
            if (count($items) < $pageSize || count($entries) >= $total) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Read one standing entry of a workspace, or of one of its users. An entry
     * of another owner is `404 STANDING_ENTRY_NOT_FOUND`, exactly like one that
     * does not exist.
     */
    public function getStandingEntry(
        string $tenantUuid,
        string $entryUuid,
        ?string $userUuid = null,
    ): StandingEntry {
        $data = $this->partnerRequest(
            'GET',
            $this->standingContextPath($tenantUuid, $userUuid)."/{$entryUuid}",
            null,
        );

        return StandingEntry::fromPayload($this->array($data['entry']));
    }

    /**
     * Save an instruction or memory the assistant is told in every conversation.
     *
     * `$kind` is `'instruction'` (a directive: "answer in formal German") or
     * `'memory'` (a fact: "manages the Hamburg site"). Without `$userUuid` it is
     * a workspace entry, told to every user of the tenant; with it, that user's
     * own.
     *
     * `$expiresOn` is the last day it applies, inclusive, in UTC: a date
     * (formatted `Y-m-d` as it stands) or a `'Y-m-d'` string. Null means the
     * entry never expires.
     *
     * The platform refuses an entry that does not fit with
     * `409 STANDING_CONTEXT_FULL` and a malformed one with
     * `422 STANDING_ENTRY_INVALID`; the exception's `$reason` says which limit.
     */
    public function createStandingEntry(
        string $tenantUuid,
        string $kind,
        string $body,
        DateTimeInterface|string|null $expiresOn = null,
        ?string $userUuid = null,
    ): StandingEntry {
        $payload = ['kind' => $kind, 'body' => $body];
        if ($expiresOn !== null) {
            $payload['expires_on'] = $this->isoDate($expiresOn);
        }

        $data = $this->partnerRequest(
            'POST',
            $this->standingContextPath($tenantUuid, $userUuid),
            $payload,
        );

        return StandingEntry::fromPayload($this->array($data['entry']));
    }

    /**
     * Change an entry's text or expiry, or retire it. Null fields are left
     * unchanged.
     *
     * Since a null `$expiresOn` keeps the expiry, clearing it — so the entry
     * never expires — takes `$clearExpiresOn = true`; passing a date as well
     * throws {@see InvalidArgumentException} before any request.
     * `$status = 'retired'` stops the entry being told without deleting it, and
     * `'active'` brings it back. A change that changes nothing is
     * `422 STANDING_ENTRY_INVALID` with `$reason` `STANDING_ENTRY_NO_CHANGES`.
     */
    public function updateStandingEntry(
        string $tenantUuid,
        string $entryUuid,
        ?string $userUuid = null,
        ?string $body = null,
        DateTimeInterface|string|null $expiresOn = null,
        bool $clearExpiresOn = false,
        ?string $status = null,
    ): StandingEntry {
        if ($clearExpiresOn && $expiresOn !== null) {
            throw new InvalidArgumentException(
                'updateStandingEntry() takes $expiresOn or $clearExpiresOn, not both.'
            );
        }

        $payload = [];
        if ($body !== null) {
            $payload['body'] = $body;
        }
        if ($clearExpiresOn) {
            $payload['expires_on'] = null;
        } elseif ($expiresOn !== null) {
            $payload['expires_on'] = $this->isoDate($expiresOn);
        }
        if ($status !== null) {
            $payload['status'] = $status;
        }

        $data = $this->partnerRequest(
            'PATCH',
            $this->standingContextPath($tenantUuid, $userUuid)."/{$entryUuid}",
            $payload,
        );

        return StandingEntry::fromPayload($this->array($data['entry']));
    }

    /**
     * Delete a standing entry for good. To stop an entry being told but keep
     * it, retire it with {@see updateStandingEntry()} instead.
     */
    public function deleteStandingEntry(
        string $tenantUuid,
        string $entryUuid,
        ?string $userUuid = null,
    ): void {
        $this->partnerRequest(
            'DELETE',
            $this->standingContextPath($tenantUuid, $userUuid)."/{$entryUuid}",
            null,
        );
    }

    /**
     * What one user's chat can reach: the skills their runs can load, the
     * partner's MCP servers that serve their application, and the active tools
     * within their reach, each saying whether the user left it on.
     *
     * A host's backend reads this on its user's behalf — for a picker behind the
     * chat's `/` ({@see Capabilities::invocableSkills()}) or a settings page of
     * switches — so the browser never asks the platform itself. The skills are
     * named as a run names them: a stored skill's name, or an MCP server's as
     * `<server>:<skill>`, which is what the chat sends as `invoked_skill`.
     */
    public function listCapabilities(string $tenantUuid, string $userUuid): Capabilities
    {
        $data = $this->partnerRequest(
            'GET',
            "/v1/partner/tenants/{$tenantUuid}/users/{$userUuid}/capabilities",
            null,
        );

        return Capabilities::fromPayload($this->array($data['capabilities'] ?? []));
    }

    /**
     * Switch an MCP server (every tool of it), a tool or a skill off for one
     * user's chats. A switch only narrows what the user is offered; switching
     * off what already is changes nothing.
     *
     * `$kind` is `'mcp_server'`, `'tool'` or `'skill'`; `$target` the server's or
     * the tool's uuid, or the skill's name as {@see listCapabilities()} lists it
     * (`<server>:<skill>` may hold `/`). A target that names nothing is
     * `422 SWITCH_TARGET_INVALID`.
     */
    public function switchOff(string $tenantUuid, string $userUuid, string $kind, string $target): CapabilitySwitch
    {
        $data = $this->partnerRequest('PUT', $this->switchPath($tenantUuid, $userUuid, $kind, $target), null);

        return CapabilitySwitch::fromPayload($this->array($data['switch']));
    }

    /**
     * Switch an MCP server, a tool or a skill back on for one user: the
     * partner's settings and the plans decide again. Switching on what was not
     * off changes nothing.
     */
    public function switchOn(string $tenantUuid, string $userUuid, string $kind, string $target): CapabilitySwitch
    {
        $data = $this->partnerRequest('DELETE', $this->switchPath($tenantUuid, $userUuid, $kind, $target), null);

        return CapabilitySwitch::fromPayload($this->array($data['switch']));
    }

    /**
     * List a workspace's skills, or one user's own.
     *
     * Without `$userUuid` these are the tenant's skills, which every run of its
     * users sees; with it, that user's own. Disabled skills are included. By
     * name. Reads every page, 100 at a time, and stops after 50 pages.
     *
     * @return list<Skill>
     */
    public function listSkills(string $tenantUuid, ?string $userUuid = null): array
    {
        $path = $this->skillsPath($tenantUuid, $userUuid);
        $pageSize = self::SKILLS_PAGE_SIZE;

        $skills = [];
        for ($page = 0; $page < self::SKILLS_MAX_PAGES; $page++) {
            $offset = $page * $pageSize;
            $data = $this->partnerRequest('GET', "{$path}?limit={$pageSize}&offset={$offset}", null);

            $listing = (array) ($data['skills'] ?? []);
            $items = (array) ($listing['items'] ?? []);
            foreach ($items as $item) {
                $skills[] = Skill::fromPayload((array) $item);
            }

            $total = (int) (((array) ($listing['pagination'] ?? []))['total'] ?? 0);
            if (count($items) < $pageSize || count($skills) >= $total) {
                break;
            }
        }

        return $skills;
    }

    /**
     * Read one skill of a workspace, or of one of its users. Another owner's is
     * `404 SKILL_NOT_FOUND`, exactly like one that does not exist.
     */
    public function getSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null): Skill
    {
        $data = $this->partnerRequest('GET', $this->skillsPath($tenantUuid, $userUuid)."/{$skillUuid}", null);

        return Skill::fromPayload($this->array($data['skill']));
    }

    /**
     * Create a skill with no supporting files, from its `SKILL.md` fields.
     *
     * Without `$userUuid` it is the workspace's, which every run of its users
     * sees; with it, that user's own. A name the owner already has is
     * `409 SKILL_NAME_EXISTS`; a field the Agent Skills specification refuses is
     * `422` naming it. A skill with files is imported whole: {@see importSkill()}.
     *
     * @param array<string, string> $metadata
     * @param list<string> $allowedTools
     * @param list<string> $disallowedTools
     */
    public function createSkill(
        string $tenantUuid,
        string $name,
        string $description,
        string $instructions,
        ?string $userUuid = null,
        ?string $license = null,
        ?string $compatibility = null,
        array $metadata = [],
        array $allowedTools = [],
        array $disallowedTools = [],
        string $status = 'active',
    ): Skill {
        $payload = [
            'name' => $name,
            'description' => $description,
            'instructions' => $instructions,
            'metadata' => (object) $metadata,
            'allowed_tools' => array_values($allowedTools),
            'disallowed_tools' => array_values($disallowedTools),
            'status' => $status,
        ];
        if ($license !== null) {
            $payload['license'] = $license;
        }
        if ($compatibility !== null) {
            $payload['compatibility'] = $compatibility;
        }

        $data = $this->partnerRequest('POST', $this->skillsPath($tenantUuid, $userUuid), $payload);

        return Skill::fromPayload($this->array($data['skill']));
    }

    /**
     * Import a skill from its directory: a zip of the folder, or its `SKILL.md`
     * alone (`$fileName` ending in `.md`).
     *
     * A name the owner already has is `409 SKILL_NAME_EXISTS`: change a skill
     * that exists with {@see replaceSkill()}. An upload the specification
     * refuses is `422 SKILL_INVALID` with its reason.
     */
    public function importSkill(
        string $tenantUuid,
        string $contents,
        string $fileName = 'skill.zip',
        ?string $userUuid = null,
        string $status = 'active',
    ): Skill {
        $data = $this->partnerUpload(
            'POST',
            $this->skillsPath($tenantUuid, $userUuid).'/import',
            $contents,
            $fileName,
            ['status' => $status],
        );

        return Skill::fromPayload($this->array($data['skill']));
    }

    /**
     * Change any of a skill's `SKILL.md` fields, or its status (`'active'` or
     * `'disabled'`); its files stay. Only the fields passed are sent.
     *
     * @param array<string, mixed> $changes the request's own names: `name`,
     *   `description`, `instructions`, `license`, `compatibility`, `metadata`,
     *   `allowed_tools`, `disallowed_tools`, `status`
     */
    public function updateSkill(string $tenantUuid, string $skillUuid, array $changes, ?string $userUuid = null): Skill
    {
        if ($changes === []) {
            throw new InvalidArgumentException('updateSkill() needs at least one field to change.');
        }

        $data = $this->partnerRequest('PATCH', $this->skillsPath($tenantUuid, $userUuid)."/{$skillUuid}", $changes);

        return Skill::fromPayload($this->array($data['skill']));
    }

    /**
     * Replace a skill with an uploaded directory: its `SKILL.md` and every file.
     * The skill keeps its uuid and status; a file the upload does not hold is
     * removed. This is how a changed `SKILL.md` reaches the platform.
     */
    public function replaceSkill(
        string $tenantUuid,
        string $skillUuid,
        string $contents,
        string $fileName = 'skill.zip',
        ?string $userUuid = null,
    ): Skill {
        $data = $this->partnerUpload(
            'PUT',
            $this->skillsPath($tenantUuid, $userUuid)."/{$skillUuid}/archive",
            $contents,
            $fileName,
            [],
        );

        return Skill::fromPayload($this->array($data['skill']));
    }

    /** A skill's whole directory as a zip: its folder, `SKILL.md` and every file. */
    public function exportSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null): string
    {
        return $this->partnerDownload($this->skillsPath($tenantUuid, $userUuid)."/{$skillUuid}/archive");
    }

    /** Delete a skill and its files. To keep it but take it out of runs, disable it with {@see updateSkill()}. */
    public function deleteSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null): void
    {
        $this->partnerRequest('DELETE', $this->skillsPath($tenantUuid, $userUuid)."/{$skillUuid}", null);
    }

    /**
     * Register the partner's own issuer as a trusted identity provider.
     *
     * `$applicationUuid` names the application the provider belongs to: a token
     * it signs logs users into that application's tenants only. An application
     * may have several providers, and any of them logs in any of its users, so
     * they must all sign the same tenant and user ids.
     *
     * `$jwksPath` is where the platform fetches the issuer's keys: a path on the
     * issuer's origin, under `/.well-known/`. It defaults to
     * `/.well-known/jwks.json`, the platform's default and the path this
     * package's JWKS route serves; a {@see SubjectTokenIssuer}'s is its
     * `jwksPath()`, and the federation config's is
     * `FederationConfig::jwksPath()`. Pass the same `$claimNames` as the
     * issuer that signs the tokens, so the two configurations cannot drift
     * apart.
     *
     * `$jwksUrl` is deprecated: pass `$jwksPath`, by name. It is still accepted,
     * and only its path is sent, so it must be on the issuer's own origin and
     * carry no query or fragment; anything else throws an
     * {@see InvalidArgumentException} before any request, as does passing both.
     *
     * `$allowJitTenants` lets a login whose tenant claim names no tenant of the
     * application create it, from the `$tenant` passed to
     * {@see federatedLogin()}. It requires `$allowJitUsers`, since that tenant's
     * users can only be created at login: the platform answers 422 to one
     * without the other.
     *
     * @param list<string> $allowedAudiences
     * @param list<string> $allowedAlgorithms
     */
    public function createIdentityProvider(
        string $applicationUuid,
        string $name,
        string $issuer,
        array $allowedAudiences,
        /** @deprecated Pass $jwksPath instead. */
        ?string $jwksUrl = null,
        array $allowedAlgorithms = self::DEFAULT_ALLOWED_ALGORITHMS,
        int $tokenMaxAgeSeconds = self::DEFAULT_TOKEN_MAX_AGE_SECONDS,
        bool $requireEmailVerified = false,
        bool $allowJitUsers = false,
        ?SubjectTokenClaimNames $claimNames = null,
        // Last, not beside $allowJitUsers: 0.6.0 adds it without moving
        // $claimNames for a caller that passes the arguments positionally.
        bool $allowJitTenants = false,
        // Last for the same reason; $jwksUrl keeps its place, deprecated.
        ?string $jwksPath = null,
    ): IdentityProvider {
        $normalizedIssuer = rtrim($issuer, '/');
        if ($jwksUrl !== null) {
            @trigger_error(
                'createIdentityProvider($jwksUrl) is deprecated: pass $jwksPath, the path'
                .' on the issuer\'s origin, instead.',
                E_USER_DEPRECATED,
            );
        }
        $resolvedJwksPath = JwksLocation::resolvePath($normalizedIssuer, $jwksPath, $jwksUrl);
        $claims = $claimNames ?? new SubjectTokenClaimNames();

        $data = $this->partnerRequest('POST', '/v1/partner/federation/providers', [
            'application_uuid' => $applicationUuid,
            'name' => $name,
            'issuer' => $normalizedIssuer,
            'jwks_path' => $resolvedJwksPath,
            'allowed_audiences' => $allowedAudiences,
            'allowed_algorithms' => $allowedAlgorithms,
            'token_max_age_seconds' => $tokenMaxAgeSeconds,
            'require_email_verified' => $requireEmailVerified,
            'user_claim' => $claims->user,
            'tenant_claim' => $claims->tenant,
            'email_claim' => $claims->email,
            'name_claim' => $claims->name,
            'allow_jit_users' => $allowJitUsers,
            'allow_jit_tenants' => $allowJitTenants,
        ]);

        return IdentityProvider::fromPayload($this->array($data['provider']));
    }

    /**
     * List the identity providers registered by this partner.
     *
     * @return list<IdentityProvider>
     */
    public function listIdentityProviders(): array
    {
        $data = $this->partnerRequest('GET', '/v1/partner/federation/providers', null);

        return array_values(array_map(
            fn (mixed $provider): IdentityProvider => IdentityProvider::fromPayload(
                $this->array($provider)
            ),
            $this->array($data['providers']),
        ));
    }

    /**
     * The public key set to publish at `<issuer>/.well-known/jwks.json`.
     *
     * Return it straight from a route — this is the whole JWKS endpoint:
     *
     *     Route::get('/.well-known/jwks.json', fn () => IOCloud::jwks());
     *
     * The path is yours to choose, on the issuer's origin and under
     * `/.well-known/`; it only has to match the `jwks_path` registered with
     * IOCloud. Contains public key material only, and is safe to cache.
     *
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        return $this->requireTokenIssuer('jwks')->jwks();
    }

    /**
     * The issuer URL, JWKS URL and path this client signs and publishes under.
     *
     * Useful for a diagnostics page, and for registering the provider without
     * repeating the values by hand: `jwks_path` is what to register, `jwks_url`
     * where {@see jwks()} is served.
     *
     * @return array{issuer: string, audience: string, jwks_url: string, jwks_path: string, kid: string}
     */
    public function federationDetails(): array
    {
        $tokenIssuer = $this->requireTokenIssuer('federationDetails');

        return [
            'issuer' => $tokenIssuer->issuer(),
            'audience' => $tokenIssuer->audience(),
            'jwks_url' => $tokenIssuer->jwksUrl(),
            'jwks_path' => $tokenIssuer->jwksPath(),
            'kid' => $tokenIssuer->signingKey()->kid(),
        ];
    }

    /**
     * Exchange a partner-signed OIDC JWT for a platform session (RFC 8693).
     *
     * Needs no partner token: the subject token is the credential, and trust is
     * decided by the identity provider its `iss` resolves to. Throws
     * {@see IOCloudTokenExchangeException} when the platform rejects the token.
     */
    public function exchangeSubjectToken(string $subjectToken): FederatedSession
    {
        $this->assertNotEmpty($subjectToken, 'subjectToken');

        // The exchange endpoint speaks the OAuth wire format, not the platform
        // envelope: a form body in, a flat JSON body out.
        $response = $this->http
            ->timeout($this->timeout)
            ->acceptJson()
            ->asForm()
            ->post(rtrim($this->baseUrl, '/').'/v1/federation/token', [
                'grant_type' => self::TOKEN_EXCHANGE_GRANT_TYPE,
                'subject_token' => $subjectToken,
                'subject_token_type' => self::JWT_TOKEN_TYPE,
            ]);

        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $errorDescription = (string) ($body['error_description'] ?? '');
            throw new IOCloudTokenExchangeException(
                statusCode: $response->status(),
                error: (string) ($body['error'] ?? 'invalid_grant'),
                errorDescription: $errorDescription !== ''
                    ? $errorDescription
                    : 'The subject token was rejected.',
            );
        }

        return FederatedSession::fromPayload($body);
    }

    /**
     * Sign the subject token for a logged-in partner user, and send nothing.
     *
     * Return it to your frontend: the chat client fetches it from your backend
     * and exchanges it at the platform's `/v1/federation/token` itself, so the
     * platform session never passes through your backend. A backend that wants
     * the session anyway passes the token to {@see exchangeSubjectToken()}.
     * Requires a `SubjectTokenIssuer` on the client.
     *
     * `$tenant` is the tenant to create if this is its first login, on a
     * provider that allows just-in-time tenants; the exchange's
     * `tenant_created` says whether that login created it. `$externalTenantId`
     * may be left out when `$tenant` carries one, and must equal it when both
     * are given.
     *
     * @param array<string, mixed> $extraClaims
     */
    public function federatedLogin(
        string $subject,
        ?string $externalTenantId = null,
        ?string $email = null,
        ?string $name = null,
        bool $emailVerified = false,
        array $extraClaims = [],
        ?TenantProfile $tenant = null,
    ): string {
        return $this->requireTokenIssuer('federatedLogin')->issue(
            subject: $subject,
            externalTenantId: $externalTenantId,
            email: $email,
            name: $name,
            emailVerified: $emailVerified,
            extraClaims: $extraClaims,
            tenant: $tenant,
        );
    }

    public function createTenantCredentials(
        string $tenantUuid,
        string $name = 'realestate-persona-sync',
    ): TenantCredential {
        $data = $this->partnerRequest(
            'POST',
            "/v1/partner/tenants/{$tenantUuid}/credentials",
            ['name' => $name],
        );

        return TenantCredential::fromPayload($this->array($data['credential']));
    }

    public function issueTenantToken(
        string $clientId,
        string $clientSecret,
        bool $forceRefresh = false,
    ): TenantToken {
        $cached = $this->tenantTokens[$clientId] ?? null;
        if (! $forceRefresh && $this->tokenIsFresh($cached)) {
            return $cached;
        }

        $data = $this->request('POST', '/v1/tenant/auth/token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);
        $token = TenantToken::fromPayload($this->array($data['token']));

        return $this->tenantTokens[$clientId] = $token;
    }

    /** @return array<string, mixed> */
    public function setUserPersona(
        string $userUuid,
        string $persona,
        string $tenantClientId,
        string $tenantClientSecret,
    ): array {
        $path = "/v1/tenant/users/{$userUuid}/persona";
        $payload = ['persona' => $persona];
        $token = $this->issueTenantToken($tenantClientId, $tenantClientSecret);
        try {
            return $this->request('PATCH', $path, $payload, $token->accessToken);
        } catch (IOCloudAuthenticationException) {
            $token = $this->issueTenantToken($tenantClientId, $tenantClientSecret, true);

            return $this->request('PATCH', $path, $payload, $token->accessToken);
        }
    }

    /**
     * Create a user inside the tenant a tenant credential belongs to.
     *
     * `$externalId` is your own id for the person — the value your subject
     * tokens carry in the user claim (`sub` by default) — and is how a federated
     * login finds the user within the token's tenant. Pre-create users this way
     * when the identity provider does not provision them just in time
     * (`allowJitUsers: false`).
     *
     * The route is tenant-scoped, so the call authenticates with the credential
     * from {@see createTenantCredentials()}, refreshing the tenant token once on
     * a 401. The user starts `pending`: activate it with
     * {@see updateUserStatus()} before it can log in.
     */
    public function createUser(
        string $name,
        string $email,
        string $tenantClientId,
        string $tenantClientSecret,
        ?string $externalId = null,
    ): User {
        $payload = ['name' => $name, 'email' => $email];
        if ($externalId !== null) {
            $payload['external_id'] = $externalId;
        }

        $data = $this->tenantRequest(
            'POST',
            '/v1/tenant/users',
            $payload,
            $tenantClientId,
            $tenantClientSecret,
        );

        return User::fromPayload($this->array($data['user']));
    }

    /**
     * Activate (`'active'`) or deactivate (`'deactivated'`) a user.
     *
     * Tenant-scoped like {@see createUser()}, and authenticated the same way. A
     * pending user cannot log in until this activates it.
     */
    public function updateUserStatus(
        string $userUuid,
        string $status,
        string $tenantClientId,
        string $tenantClientSecret,
    ): User {
        $data = $this->tenantRequest(
            'PATCH',
            "/v1/tenant/users/{$userUuid}/status",
            ['status' => $status],
            $tenantClientId,
            $tenantClientSecret,
        );

        return User::fromPayload($this->array($data['user']));
    }

    /**
     * The configured token issuer, or a message naming what to configure.
     *
     * Federation is optional: an application that only provisions tenants never
     * needs a signing key, so every federation entry point checks here rather
     * than failing when the client is built.
     */
    private function requireTokenIssuer(string $calledMethod): SubjectTokenIssuer
    {
        if ($this->tokenIssuer === null) {
            throw new IOCloudFederationException(
                "{$calledMethod}() needs federation to be configured. Run"
                .' `php artisan iocloud:keys`, then set IOCLOUD_FEDERATION_ISSUER'
                .' to the public base URL IOCloud fetches your JWKS from.'
            );
        }

        return $this->tokenIssuer;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function partnerRequest(string $method, string $path, ?array $payload): array
    {
        $token = $this->issuePartnerToken();
        try {
            return $this->request($method, $path, $payload, $token->accessToken);
        } catch (IOCloudAuthenticationException) {
            $token = $this->issuePartnerToken(true);

            return $this->request($method, $path, $payload, $token->accessToken);
        }
    }

    /**
     * The tenant-token twin of {@see partnerRequest()}: issues (or reuses) the
     * credential's tenant token and refreshes it once on a 401.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function tenantRequest(
        string $method,
        string $path,
        array $payload,
        string $tenantClientId,
        string $tenantClientSecret,
    ): array {
        $token = $this->issueTenantToken($tenantClientId, $tenantClientSecret);
        try {
            return $this->request($method, $path, $payload, $token->accessToken);
        } catch (IOCloudAuthenticationException) {
            $token = $this->issueTenantToken($tenantClientId, $tenantClientSecret, true);

            return $this->request($method, $path, $payload, $token->accessToken);
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        ?array $payload,
        ?string $accessToken = null,
    ): array {
        $request = $this->http->timeout($this->timeout)->acceptJson()->asJson();
        if ($accessToken !== null) {
            $request = $request->withToken($accessToken);
        }
        // A GET carries no body; sending one is rejected by some proxies.
        $options = $payload === null ? [] : ['json' => $payload];

        return $this->decoded($request->send($method, rtrim($this->baseUrl, '/').$path, $options));
    }

    /**
     * A response's `data`, or the platform's error raised as an exception: an
     * {@see IOCloudAuthenticationException} on a 401, else an
     * {@see IOCloudAPIException}.
     *
     * @return array<string, mixed>
     */
    private function decoded(Response $response): array
    {
        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];

        if ($response->successful()) {
            return $this->array($body['data'] ?? $body);
        }

        $type = $response->status() === 401
            ? IOCloudAuthenticationException::class
            : IOCloudAPIException::class;
        $detail = is_array($body['error'] ?? null) ? $body['error'] : [];
        $reason = $detail['reason'] ?? null;
        throw new $type(
            statusCode: $response->status(),
            errorCode: (string) ($body['code'] ?? 'IOCLOUD_API_ERROR'),
            message: (string) ($body['message'] ?? $response->body() ?: 'IOCloud API request failed.'),
            reason: is_string($reason) ? $reason : null,
            fields: $this->errorFields($detail['fields'] ?? null),
        );
    }

    /**
     * A validation error's `error.fields`: each field path and its messages.
     *
     * @return array<string, list<string>>
     */
    private function errorFields(mixed $fields): array
    {
        if (! is_array($fields)) {
            return [];
        }

        $parsed = [];
        foreach ($fields as $field => $messages) {
            $parsed[(string) $field] = array_values(array_map(
                static fn (mixed $message): string => (string) $message,
                is_array($messages) ? $messages : [$messages],
            ));
        }

        return $parsed;
    }

    /** The workspace family, or the personal one when a user is named. */
    private function standingContextPath(string $tenantUuid, ?string $userUuid): string
    {
        return $userUuid === null
            ? "/v1/partner/tenants/{$tenantUuid}/standing-context"
            : "/v1/partner/tenants/{$tenantUuid}/users/{$userUuid}/standing-context";
    }

    /** The workspace's skills, or the user's own when a user is named. */
    private function skillsPath(string $tenantUuid, ?string $userUuid): string
    {
        return $userUuid === null
            ? "/v1/partner/tenants/{$tenantUuid}/skills"
            : "/v1/partner/tenants/{$tenantUuid}/users/{$userUuid}/skills";
    }

    /**
     * One switch's path: the target encoded a segment at a time, since a server's
     * skill (`<server>:<path>`) may hold `/`, which the platform's route keeps.
     */
    private function switchPath(string $tenantUuid, string $userUuid, string $kind, string $target): string
    {
        if (! in_array($kind, self::SWITCH_KINDS, true)) {
            throw new InvalidArgumentException('$kind must be one of '.implode(', ', self::SWITCH_KINDS).'.');
        }
        $segments = array_map('rawurlencode', explode('/', trim($target)));

        return "/v1/partner/tenants/{$tenantUuid}/users/{$userUuid}/switches/{$kind}/".implode('/', $segments);
    }

    /**
     * A partner request that uploads one file as `file`, with `$fields` beside it,
     * refreshing the partner token once on a 401.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function partnerUpload(string $method, string $path, string $contents, string $fileName, array $fields): array
    {
        $send = function (string $accessToken) use ($method, $path, $contents, $fileName, $fields): array {
            // The attached file joins the form only through a `multipart` option.
            $request = $this->http->timeout($this->timeout)->acceptJson()->withToken($accessToken)
                ->attach('file', $contents, $fileName);

            return $this->decoded($request->send($method, rtrim($this->baseUrl, '/').$path, ['multipart' => $fields]));
        };

        try {
            return $send($this->issuePartnerToken()->accessToken);
        } catch (IOCloudAuthenticationException) {
            return $send($this->issuePartnerToken(true)->accessToken);
        }
    }

    /**
     * A partner `GET` that answers bytes (a skill's zip), refreshing the partner
     * token once on a 401; an error raises as every request's does.
     */
    private function partnerDownload(string $path): string
    {
        $send = function (string $accessToken) use ($path): string {
            $response = $this->http->timeout($this->timeout)->withToken($accessToken)
                ->get(rtrim($this->baseUrl, '/').$path);
            if (! $response->successful()) {
                $this->decoded($response);
            }

            return $response->body();
        };

        try {
            return $send($this->issuePartnerToken()->accessToken);
        } catch (IOCloudAuthenticationException) {
            return $send($this->issuePartnerToken(true)->accessToken);
        }
    }

    /** A calendar day as the platform takes it, `Y-m-d`. */
    private function isoDate(DateTimeInterface|string $value): string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    private function tokenIsFresh(PartnerToken|TenantToken|null $token): bool
    {
        if ($token === null) {
            return false;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $token->expiresAt > $now->modify('+30 seconds');
    }

    private function assertNotEmpty(string $value, string $name): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("{$name} must not be empty");
        }
    }

    /**
     * Partner client credentials, checked at the point of use.
     *
     * Only calls that need a partner token reach here — the JWKS document and the
     * RFC 8693 exchange do not — so an application can federate logins without
     * ever configuring these.
     */
    private function assertPartnerCredentialsConfigured(): void
    {
        if (trim($this->clientId) === '' || trim($this->clientSecret) === '') {
            throw new IOCloudConfigurationException(
                'This call needs partner client credentials. Set'
                .' iocloud.client_id and iocloud.client_secret'
                .' (IOCLOUD_CLIENT_ID / IOCLOUD_CLIENT_SECRET).'
            );
        }
    }

    /** @return array<string, mixed> */
    private function array(mixed $value): array
    {
        if (! is_array($value)) {
            throw new IOCloudAPIException(500, 'INVALID_RESPONSE', 'Unexpected IOCloud API response.');
        }

        return $value;
    }
}
