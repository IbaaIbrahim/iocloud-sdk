<?php

namespace IOCloud\Laravel\Data;

/**
 * What one kind of step costs a tenant's allowance under its plan.
 *
 * A step takes what the partner pays for it times `weight` from the tenant's and
 * the user's allowance; the partner's own bill does not change. All three
 * `tool*` fields are null for the agent's own LLM calls.
 */
final readonly class PlanWeight
{
    public function __construct(
        public ?string $toolUuid,
        public ?string $toolSlug,
        public ?string $toolName,
        public float $weight,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            toolUuid: $payload['tool_uuid'] ?? null,
            toolSlug: $payload['tool_slug'] ?? null,
            toolName: $payload['tool_name'] ?? null,
            weight: (float) $payload['weight'],
        );
    }
}
