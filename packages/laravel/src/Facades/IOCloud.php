<?php

namespace IOCloud\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use IOCloud\Laravel\IOCloudClient;

/**
 * @method static \IOCloud\Laravel\Data\PartnerToken issuePartnerToken(bool $forceRefresh = false)
 * @method static \IOCloud\Laravel\Data\Tenant createTenant(string $applicationUuid, string $name, ?string $slug = null, ?string $contactEmail = null, ?string $externalId = null)
 * @method static \IOCloud\Laravel\Data\Tenant setTenantExternalId(string $tenantUuid, ?string $externalId)
 * @method static list<\IOCloud\Laravel\Data\StandingEntry> listStandingEntries(string $tenantUuid, ?string $userUuid = null, bool $includeRetired = false)
 * @method static \IOCloud\Laravel\Data\StandingEntry getStandingEntry(string $tenantUuid, string $entryUuid, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\StandingEntry createStandingEntry(string $tenantUuid, string $kind, string $body, \DateTimeInterface|string|null $expiresOn = null, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\StandingEntry updateStandingEntry(string $tenantUuid, string $entryUuid, ?string $userUuid = null, ?string $body = null, \DateTimeInterface|string|null $expiresOn = null, bool $clearExpiresOn = false, ?string $status = null)
 * @method static void deleteStandingEntry(string $tenantUuid, string $entryUuid, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\Capabilities listCapabilities(string $tenantUuid, string $userUuid)
 * @method static \IOCloud\Laravel\Data\CapabilitySwitch switchOff(string $tenantUuid, string $userUuid, string $kind, string $target)
 * @method static \IOCloud\Laravel\Data\CapabilitySwitch switchOn(string $tenantUuid, string $userUuid, string $kind, string $target)
 * @method static list<\IOCloud\Laravel\Data\Skill> listSkills(string $tenantUuid, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\Skill getSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\Skill createSkill(string $tenantUuid, string $name, string $description, string $instructions, ?string $userUuid = null, ?string $license = null, ?string $compatibility = null, array $metadata = [], array $allowedTools = [], array $disallowedTools = [], string $status = 'active')
 * @method static \IOCloud\Laravel\Data\Skill importSkill(string $tenantUuid, string $contents, string $fileName = 'skill.zip', ?string $userUuid = null, string $status = 'active')
 * @method static \IOCloud\Laravel\Data\Skill updateSkill(string $tenantUuid, string $skillUuid, array $changes, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\Skill replaceSkill(string $tenantUuid, string $skillUuid, string $contents, string $fileName = 'skill.zip', ?string $userUuid = null)
 * @method static string exportSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null)
 * @method static void deleteSkill(string $tenantUuid, string $skillUuid, ?string $userUuid = null)
 * @method static \IOCloud\Laravel\Data\IdentityProvider createIdentityProvider(string $applicationUuid, string $name, string $issuer, array $allowedAudiences, ?string $jwksUrl = null, array $allowedAlgorithms = ['RS256'], int $tokenMaxAgeSeconds = 900, bool $requireEmailVerified = false, bool $allowJitUsers = false, ?\IOCloud\Laravel\Data\SubjectTokenClaimNames $claimNames = null, bool $allowJitTenants = false, ?string $jwksPath = null)
 * @method static list<\IOCloud\Laravel\Data\IdentityProvider> listIdentityProviders()
 * @method static array{keys: list<array<string, string>>} jwks()
 * @method static array{issuer: string, audience: string, jwks_url: string, jwks_path: string, kid: string} federationDetails()
 * @method static \IOCloud\Laravel\Data\FederatedSession exchangeSubjectToken(string $subjectToken)
 * @method static string federatedLogin(string $subject, ?string $externalTenantId = null, ?string $email = null, ?string $name = null, bool $emailVerified = false, array $extraClaims = [], ?\IOCloud\Laravel\Data\TenantProfile $tenant = null)
 * @method static \IOCloud\Laravel\Data\TenantCredential createTenantCredentials(string $tenantUuid, string $name = 'realestate-persona-sync')
 * @method static \IOCloud\Laravel\Data\TenantToken issueTenantToken(string $clientId, string $clientSecret, bool $forceRefresh = false)
 * @method static array<string, mixed> setUserPersona(string $userUuid, string $persona, string $tenantClientId, string $tenantClientSecret)
 * @method static \IOCloud\Laravel\Data\User createUser(string $name, string $email, string $tenantClientId, string $tenantClientSecret, ?string $externalId = null)
 * @method static \IOCloud\Laravel\Data\User updateUserStatus(string $userUuid, string $status, string $tenantClientId, string $tenantClientSecret)
 *
 * @see IOCloudClient
 */
final class IOCloud extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IOCloudClient::class;
    }
}
