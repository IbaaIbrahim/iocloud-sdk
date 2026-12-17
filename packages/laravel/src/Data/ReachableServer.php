<?php

namespace IOCloud\Laravel\Data;

/**
 * One of the partner's MCP servers that serves the user's application; `enabled`
 * says the user left it, and so its tools, on.
 */
final readonly class ReachableServer
{
    public function __construct(
        public string $uuid,
        public string $name,
        public bool $enabled,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            uuid: (string) $payload['uuid'],
            name: (string) $payload['name'],
            enabled: (bool) ($payload['enabled'] ?? true),
        );
    }
}
