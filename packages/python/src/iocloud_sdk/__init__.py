"""IOCloud SDK.

Signing keys and subject-token minting live in :mod:`iocloud_sdk.federation`
and need the optional ``federation`` extra
(``pip install "iocloud-sdk[federation]"``). Importing them from the submodule
keeps that dependency boundary visible, and keeps installations that only call
the HTTP API free of the crypto dependencies::

    from iocloud_sdk.federation import FederationSigningKey, SubjectTokenIssuer
"""

from .client import JWT_TOKEN_TYPE, TOKEN_EXCHANGE_GRANT_TYPE, IOCloudClient
from .exceptions import (
    IOCloudAPIError,
    IOCloudAuthenticationError,
    IOCloudError,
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
    PlanWeight,
    ProvisionedBalance,
    ProvisionedTopup,
    ReachableServer,
    ReachableSkill,
    ReachableTool,
    Skill,
    SkillFile,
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
    TopupPackagePlan,
    TopupPurchase,
    User,
)

__all__ = [
    "Capabilities",
    "CapabilitySwitch",
    "FederatedSession",
    "IOCloudAPIError",
    "IOCloudAuthenticationError",
    "IOCloudClient",
    "IOCloudError",
    "IOCloudFederationError",
    "IOCloudTokenExchangeError",
    "IdentityProvider",
    "JWT_TOKEN_TYPE",
    "PartnerToken",
    "PlanSubscription",
    "PlanWeight",
    "ProvisionedBalance",
    "ProvisionedTopup",
    "ReachableServer",
    "ReachableSkill",
    "ReachableTool",
    "SWITCH_KINDS",
    "Skill",
    "SkillFile",
    "StandingEntry",
    "SubjectTokenClaimNames",
    "TOKEN_EXCHANGE_GRANT_TYPE",
    "Tenant",
    "TenantCredential",
    "TenantPlan",
    "TenantProfile",
    "TenantSubscription",
    "TenantToken",
    "TenantTopup",
    "TopupPackage",
    "TopupPackagePlan",
    "TopupPurchase",
    "User",
]
