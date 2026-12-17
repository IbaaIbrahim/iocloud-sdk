<?php

namespace IOCloud\Laravel\Data;

/**
 * One active tool within the user's reach: the platform's, or one of the
 * partner's MCP servers'. `description` is its first 500 characters. `enabled`
 * says the user left it, and its server, on. A tool listed may still not be
 * offered to a run: the plans and the partner's setting decide that.
 */
final readonly class ReachableTool
{
    public function __construct(
        public string $uuid,
        public string $slug,
        public string $name,
        public string $description,
        public bool $enabled,
        public ?string $server,
        public ?string $serverUuid,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $server = $payload['server'] ?? null;
        $serverUuid = $payload['server_uuid'] ?? null;

        return new self(
            uuid: (string) $payload['uuid'],
            slug: (string) $payload['slug'],
            name: (string) $payload['name'],
            description: (string) ($payload['description'] ?? ''),
            enabled: (bool) ($payload['enabled'] ?? true),
            server: $server === null ? null : (string) $server,
            serverUuid: $serverUuid === null ? null : (string) $serverUuid,
        );
    }
}
