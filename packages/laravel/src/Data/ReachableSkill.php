<?php

namespace IOCloud\Laravel\Data;

/**
 * One skill a user's chat runs can load.
 *
 * `name` is how a run and a typed `/name` name it: a stored skill's name, or an
 * MCP server's as `<server>:<skill>`. `scope` is `'platform'`, `'partner'`,
 * `'tenant'`, `'user'` or `'mcp_server'`; `source` is `'mine'` for the user's own
 * skill and `'system'` for one given to them. `userInvocable` says the user may
 * invoke it (a picker, a typed `/name`), `modelInvocable` that the model may load
 * it on its own, and `enabled` that the user left it on. A picker shows the
 * skills that are user-invocable and enabled.
 */
final readonly class ReachableSkill
{
    public function __construct(
        public string $name,
        public string $description,
        public string $scope,
        public string $source,
        public bool $userInvocable,
        public bool $modelInvocable,
        public bool $enabled,
        public ?string $server,
    ) {
    }

    public function isMine(): bool
    {
        return $this->source === 'mine';
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $server = $payload['server'] ?? null;

        return new self(
            name: (string) $payload['name'],
            description: (string) ($payload['description'] ?? ''),
            scope: (string) $payload['scope'],
            source: (string) $payload['source'],
            userInvocable: (bool) ($payload['user_invocable'] ?? true),
            modelInvocable: (bool) ($payload['model_invocable'] ?? true),
            enabled: (bool) ($payload['enabled'] ?? true),
            server: $server === null ? null : (string) $server,
        );
    }
}
