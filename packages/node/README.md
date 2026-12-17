# IOCloud Node.js SDK

> **Not on npm yet.** `@iocloud/sdk` has never been published — no `node-v*` tag
> has been pushed — so the command below will not resolve. Until the first
> release, depend on `packages/node` from a checkout. See
> [Releases](../../README.md#releases).

```bash
npm install @iocloud/sdk
```

```ts
import { IOCloudClient } from "@iocloud/sdk";

const client = new IOCloudClient({
  clientId: process.env.IOCLOUD_CLIENT_ID!,
  clientSecret: process.env.IOCLOUD_CLIENT_SECRET!,
  baseUrl: process.env.IOCLOUD_BASE_URL!,
});

const tenant = await client.createTenant({
  applicationUuid: "11111111-1111-1111-1111-111111111111",
  name: "Acme workspace",
  contactEmail: "ops@acme.example", // optional
  externalId: "acme-tenant-1", // optional: the tenant claim your tokens carry
});
```

The platform generates the tenant's slug from its name and returns it as
`tenant.slug` (`acme-workspace-5d3c1a7e`, say), so `createTenant` takes none.
`tenant.contactEmail` is `null` for a tenant created without one.

Partner and tenant tokens are cached until shortly before expiration. An
authenticated request that returns `401` is retried once with a refreshed
token. API failures throw `IOCloudAPIError`; authentication failures throw
`IOCloudAuthenticationError`.

## Standing context

Standing context is the short instructions and memories the assistant is told
in every conversation: a workspace's, which every user of the tenant gets, and
one user's personal entries, on top of them. Leave `userUuid` out to manage the
workspace's; pass it to manage that user's. All five calls use the partner
token:

```ts
import { IOCloudAPIError } from "@iocloud/sdk";

const entry = await client.createStandingEntry({
  tenantUuid: tenant.uuid,
  kind: "instruction",               // or "memory"
  body: "Answer in formal German.",
  expiresOn: "2026-12-31",           // optional: the last day it applies, UTC
});
const note = await client.createStandingEntry({
  tenantUuid: tenant.uuid,
  userUuid: user.uuid,
  kind: "memory",
  body: "Manages the Hamburg site.",
});

const entries = await client.listStandingEntries({ tenantUuid: tenant.uuid });
const mine = await client.listStandingEntries({
  tenantUuid: tenant.uuid,
  userUuid: user.uuid,
  includeRetired: true,
});
await client.getStandingEntry({ tenantUuid: tenant.uuid, entryUuid: entry.uuid });

await client.updateStandingEntry({
  tenantUuid: tenant.uuid,
  entryUuid: entry.uuid,
  body: "Answer in formal English.",
});
await client.updateStandingEntry({
  tenantUuid: tenant.uuid,
  entryUuid: entry.uuid,
  expiresOn: null,                   // clears it: never expires
});
await client.updateStandingEntry({
  tenantUuid: tenant.uuid,
  entryUuid: entry.uuid,
  status: "retired",                 // kept, no longer told
});
await client.deleteStandingEntry({
  tenantUuid: tenant.uuid,
  userUuid: user.uuid,
  entryUuid: note.uuid,
});
```

`updateStandingEntry` changes only what you pass: leave `expiresOn` out (or
`undefined`) to keep the expiry, pass `null` to clear it, or `"YYYY-MM-DD"` to
set it. `body` and `status` work the same way, without the `null`.

Each result is a `StandingEntry`: `uuid`, `scope` (`"tenant"` or `"user"`),
`kind`, `body`, `status` (`"active"` or `"retired"`), `expiresOn`
(`"YYYY-MM-DD"` — a calendar day, so a string — or `null`), `expired`, `source`
(`"agent"` when the assistant saved it, `"api"` otherwise), `sourceJobUuid`,
`createdAt` and `updatedAt`. A listing includes expired entries, flagged
`expired`, and retired ones only with `includeRetired: true`; it reads 100
entries a request and stops after 50 pages.

The platform enforces its limits for each owner — its active, unexpired
instructions together at most 4,000 characters, one memory at most 300, at most
50 active, unexpired memories — and refuses with an `IOCloudAPIError` whose
`reason` says why:

```ts
try {
  await client.createStandingEntry({ tenantUuid, kind: "memory", body: text });
} catch (error) {
  if (!(error instanceof IOCloudAPIError)) throw error;
  error.code;    // "STANDING_CONTEXT_FULL" (409) or "STANDING_ENTRY_INVALID" (422), …
  error.reason;  // e.g. "STANDING_ENTRY_TOO_LONG"; null when the response has none
  error.fields;  // a VALIDATION_ERROR's invalid fields; {} otherwise
}
```

`STANDING_ENTRY_INVALID`'s reason is one of `STANDING_ENTRY_EMPTY`,
`STANDING_ENTRY_TOO_LONG`, `STANDING_ENTRY_INVALID_EXPIRY` and
`STANDING_ENTRY_NO_CHANGES`. A `404` is `STANDING_ENTRY_NOT_FOUND`,
`TENANT_NOT_FOUND` (not one of your tenants) or `USER_NOT_FOUND` (not a user of
that tenant). See [Standing context](../../README.md#standing-context).

## Skills, switches and what a user's chat can reach

A skill is an Agent Skills directory the platform stores: a workspace's, which
every run of the tenant's users sees, or one user's own. Leave `userUuid` out
for the workspace's; pass it for that user's. A user's backend settings page can
also switch MCP servers, tools and skills off for that user:

```ts
const capabilities = await client.listCapabilities({ tenantUuid, userUuid });
const picker = capabilities.skills.filter((skill) => skill.userInvocable && skill.enabled);

await client.switchOff({ tenantUuid, userUuid, kind: "skill", target: "crm:refunds" });
await client.switchOn({ tenantUuid, userUuid, kind: "skill", target: "crm:refunds" });

const skill = await client.importSkill({ tenantUuid, userUuid, contents: zipBytes, fileName: "report.zip" });
const workspaceSkills = await client.listSkills({ tenantUuid });
await client.updateSkill({ tenantUuid, skillUuid: skill.uuid, status: "disabled" });
await client.replaceSkill({ tenantUuid, skillUuid: skill.uuid, contents: newZipBytes });
const zip: Uint8Array = await client.exportSkill({ tenantUuid, skillUuid: skill.uuid });
await client.deleteSkill({ tenantUuid, skillUuid: skill.uuid });
```

`contents` is a `Uint8Array`, an `ArrayBuffer` or a string; a `fileName` ending
in `.md` uploads a `SKILL.md` alone. `updateSkill` sends only the camelCase
fields you pass and throws a `TypeError` when you pass none. A second import of
a name the owner has is `409 SKILL_NAME_EXISTS`: replace that skill instead. See
[Skills, switches and what a user's chat can reach](../../README.md#skills-switches-and-what-a-users-chat-can-reach).

## Federation: signing your users into IOCloud

Federating means your application acts as a small OIDC issuer — it signs a
short-lived JWT for each user who logs in, and publishes the matching public key
so IOCloud can verify it. The SDK owns the keypair, the JWKS document, the token,
and the RFC 8693 exchange, on `node:crypto` alone — no extra dependency.

### Generate and persist a keypair

```ts
import { writeFileSync } from "node:fs";
import { FederationSigningKey } from "@iocloud/sdk";

const signingKey = FederationSigningKey.generate();

// Store this as a secret; reload it on boot so the published kid stays stable.
writeFileSync("federation-private-key.pem", signingKey.privateKeyPem);

signingKey.kid;      // RFC 7638 thumbprint, derived from the key itself
signingKey.jwks();   // serve this at <issuer>/.well-known/jwks.json
```

The key id is derived from the key, not random, so a reloaded key keeps its `kid`
and a published JWKS always matches the tokens you sign.

### Publish the JWKS from your own route

`signingKey.jwks()` — or `client.jwks()` once a token issuer is configured —
returns the document. Route it on the issuer's origin, under `/.well-known/`;
the path only has to match the `jwksPath` you register. With Express:

```ts
app.get("/.well-known/jwks.json", (_request, response) => {
  response.json(client.jwks());
});
```

```jsonc
{
  "keys": [
    {"kty": "RSA", "use": "sig", "alg": "RS256", "kid": "Z8uGuex…", "n": "vFj4…", "e": "AQAB"}
  ]
}
```

Public key material only — safe to serve publicly and to cache.
`client.federationDetails()` returns the `issuer`, `audience`, `jwksUrl` (where
to serve it), `jwksPath` (what to register), and `kid` in use.

### Register the issuer, once

```ts
import { IOCloudClient, SubjectTokenIssuer } from "@iocloud/sdk";

const tokenIssuer = new SubjectTokenIssuer({
  signingKey,
  issuer: "https://portal.acme.example",
  audience: "ai-ecosystem",
  tokenTtlSeconds: 300,
});

const client = new IOCloudClient({
  clientId: process.env.IOCLOUD_CLIENT_ID!,
  clientSecret: process.env.IOCLOUD_CLIENT_SECRET!,
  baseUrl: process.env.IOCLOUD_BASE_URL!,
  tokenIssuer,
});

const provider = await client.createIdentityProvider({
  applicationUuid: "11111111-1111-1111-1111-111111111111",
  name: "Acme Portal",
  issuer: tokenIssuer.issuer,
  allowedAudiences: [tokenIssuer.audience],
  jwksPath: tokenIssuer.jwksPath,
  requireEmailVerified: true,
  allowJitUsers: true,
  claimNames: tokenIssuer.claimNames,
});

// Give a tenant of that application the organisation id your tokens carry, or
// pass `externalId` to createTenant. Without it, logins fail with
// `invalid_target`; `externalId: null` clears it again.
await client.setTenantExternalId({
  tenantUuid: tenant.uuid,
  externalId: "acme-tenant-1",
});
```

The provider belongs to that application: a token it signs logs users into the
application's tenants only. An application may have several providers, and any
of them logs in any of its users, so they must all sign the same tenant and user
ids. A tenant's `externalId` is unique within its application; one another
tenant holds is refused with `TENANT_EXTERNAL_ID_TAKEN`.

Passing the issuer's own `jwksPath` and `claimNames` is what keeps the
registration and the tokens you sign from drifting apart. IOCloud fetches the keys
from the issuer's origin plus `jwksPath` — a path under `/.well-known/`,
`/.well-known/jwks.json` when omitted — and from nowhere else.

`jwksUrl` is deprecated, with a one-time `DeprecationWarning`: the SDK sends only
its path, so it must be on the issuer's own origin and carry no query or
fragment, or `createIdentityProvider` throws a `TypeError` before any request.

`listIdentityProviders()` reads back what IOCloud has stored: each provider's
`issuerOrigin` and `jwksPath`, and its `jwksUrl`, derived from the two. Pass
`allowJitTenants: true` as well to create tenants at their first login (see
below).

### Give your frontend a subject token

Your frontend's chat client asks your backend for a subject token, through the
callback you pass it, and exchanges the token with IOCloud itself. The endpoint
it calls sits behind your own login and returns what this call signs:

```ts
const subjectToken = client.federatedLogin({
  subject: user.id,                  // stable and never reused
  externalTenantId: user.tenantId,
  email: user.email,
  name: user.name,
  emailVerified: true,
});
// Respond with { subject_token: subjectToken }.
```

`federatedLogin` signs the subject token with your private key and returns it,
synchronously; it sends nothing. The chat client exchanges it (RFC 8693):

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
the session itself calls `exchangeSubjectToken(token)`, which returns it as a
`FederatedSession`; that is also how to exchange a token signed elsewhere.

`subject` is the identity key IOCloud stores — the user's `externalId` within
its tenant. It must be stable across logins and never reused for a different
person — an email change at your end must not change it.

A rejected exchange answers `400` with an RFC 6749 body, `error` and
`error_description`; `exchangeSubjectToken` throws it as
`IOCloudTokenExchangeError`:

| `error` | Cause |
| --- | --- |
| `invalid_grant` | Unknown or disabled issuer, signature does not verify against the published JWKS, wrong audience, token expired or replayed, missing claims, unverified email where required, a subject no user of the tenant has as its `externalId` with JIT provisioning off, a user that is not active — a pre-created user is `pending` until activated — or a malformed `tenant_profile` when the tenant must be created. |
| `invalid_target` | No tenant of the provider's application has the tenant claim as its `externalId` and this login may not create one, that tenant is not active, the profile's `planCode` names none of your tenant plans, or, rarely, the tenant could not be created. |

`IOCloudFederationError` signals local misconfiguration — an unreadable PEM, a
missing token issuer — before any request is made.

### Federation with just-in-time provisioning off

With `allowJitUsers: false`, a login reaches only a user that already exists.
Create each one with the `sub` your tokens will carry as its `externalId`, then
activate it — a user created this way starts `pending`. The user endpoints are
tenant-scoped, so these calls take a tenant credential instead of the partner
token, and refresh the tenant token once on a `401`:

```ts
// The secret is returned once, at creation: persist it for later user calls.
const credential = await client.createTenantCredentials(tenant.uuid);
const tenantCredential = {
  tenantClientId: credential.clientId,
  tenantClientSecret: credential.clientSecret,
};

const user = await client.createUser({
  name: "Dana Okafor",
  email: "dana.okafor@acme.example",
  externalId: "acme-user-1001", // the `sub` your tokens carry
  ...tenantCredential,
});
user.status; // "pending"

await client.updateUserStatus({
  userUuid: user.uuid,
  status: "active",
  ...tenantCredential,
});

const subjectToken = client.federatedLogin({
  subject: "acme-user-1001",
  externalTenantId: "acme-tenant-1",
});
```

An `externalId` another user of the tenant already holds is refused with
`USER_EXTERNAL_ID_TAKEN`. `status: "deactivated"` stops a user's logins without
deleting it.

### Creating the tenant at its first login

With `allowJitTenants: true` — which requires `allowJitUsers: true`, or the
platform answers `422` — a login whose tenant claim names no tenant of the
provider's application creates that tenant from the `TenantProfile` you pass as
`tenant`: the external id, name and optional contact email `createTenant`
takes, plus an optional plan (below). The external id is the login's tenant
claim, and becomes the tenant's `externalId`; the login's user is created just
in time in it, so the login needs `email`:

```ts
import type { TenantProfile } from "@iocloud/sdk";

const tenant: TenantProfile = {
  externalTenantId: "acme-tenant-1",
  name: "Acme Ltd",
  contactEmail: "ops@acme.example",
};

const subjectToken = client.federatedLogin({
  subject: "acme-user-1001",
  email: "dana.okafor@acme.example",
  tenant,
});
```

A tenant created without a plan has none, so it draws on your credits uncapped
until you subscribe it with `subscribeTenant`. The exchange that creates it
answers `tenant_created: true`, but your chat client receives that answer, not
your backend. So name one of your tenant plans by its code instead, and the
login creates the tenant on that plan, with nothing to subscribe afterwards:

```ts
const subjectToken = client.federatedLogin({
  subject: "acme-user-1001",
  email: "dana.okafor@acme.example",
  tenant: { externalTenantId: "acme-tenant-1", name: "Acme Ltd", planCode: "growth" },
});
```

The tenant is then subscribed to that plan, on a monthly billing cycle and
active at once, as `subscribeTenant` leaves it by default, with its cap and the
cap of the login's user provisioned from the plan, all in the same transaction
as the tenant: it exists on its plan or not at all. The code is matched
exactly, case included, against the `planCode` you set on the plan in the
Admin Dashboard, which `listTenantPlans()` returns as `plan.planCode` (`null`
for a plan without one). A code none of your plans has refuses the login with
`invalid_target` and creates nothing.

The profile's `externalTenantId` is sent once, as the tenant claim, so
`federatedLogin` needs no `externalTenantId` of its own; pass both and they
must be the same id, or the SDK refuses the login before signing, since the
platform finds and creates the tenant by the claim alone. The rest is signed as
the subject token's `tenant_profile` claim, under that name whatever
`claimNames` say, and `extraClaims` can neither set nor override it. Leave out
`contactEmail` and `planCode` and the claim carries the name alone. The profile creates a tenant and never updates one: once the tenant
exists it is ignored, so passing it on every login is harmless, and it never
changes an existing tenant's plan. The SDK refuses an empty name, or an empty
contact email, plan code or external tenant id when one is given, with
`IOCloudFederationError`
before signing; the platform judges the rest and answers a malformed profile
with `invalid_grant`.

The exchange's `tenant_created` is true only for the login that created the
tenant; `exchangeSubjectToken` reads it as `session.tenantCreated`. A platform
that predates just-in-time tenants sends neither `tenant_uuid` nor
`tenant_created`, so they read as `null` and `false` — and a provider's
`allowJitTenants` as `false`.

### Rotating keys

Publish both keys while tokens signed by the old one are still in flight;
verifiers select by `kid`:

```ts
import { buildJwks } from "@iocloud/sdk";

buildJwks(currentKey, retiringKey);
```
