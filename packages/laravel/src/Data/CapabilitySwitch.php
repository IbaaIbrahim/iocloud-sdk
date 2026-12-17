<?php

namespace IOCloud\Laravel\Data;

/**
 * One switch as it now stands: `kind` is `'mcp_server'`, `'tool'` or `'skill'`,
 * `target` the server's or the tool's uuid or the skill's listed name, as the
 * platform stored it, and `enabled` whether the thing is now on for the user.
 */
final readonly class CapabilitySwitch
{
    public function __construct(
        public string $kind,
        public string $target,
        public bool $enabled,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            kind: (string) $payload['kind'],
            target: (string) $payload['target'],
            enabled: (bool) $payload['enabled'],
        );
    }
}
