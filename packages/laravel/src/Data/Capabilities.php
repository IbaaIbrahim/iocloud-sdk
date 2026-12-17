<?php

namespace IOCloud\Laravel\Data;

/**
 * What one user's chat can reach: the skills their runs can load, the partner's
 * MCP servers that serve their application, and the active tools within their
 * reach, each saying whether the user left it on.
 */
final readonly class Capabilities
{
    /**
     * @param list<ReachableSkill> $skills
     * @param list<ReachableServer> $mcpServers
     * @param list<ReachableTool> $tools
     */
    public function __construct(
        public array $skills,
        public array $mcpServers,
        public array $tools,
    ) {
    }

    /**
     * The skills a picker offers: those the user may invoke and left on.
     *
     * @return list<ReachableSkill>
     */
    public function invocableSkills(): array
    {
        return array_values(array_filter(
            $this->skills,
            static fn (ReachableSkill $skill): bool => $skill->userInvocable && $skill->enabled,
        ));
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            skills: array_values(array_map(
                static fn (mixed $skill): ReachableSkill => ReachableSkill::fromPayload((array) $skill),
                (array) ($payload['skills'] ?? []),
            )),
            mcpServers: array_values(array_map(
                static fn (mixed $server): ReachableServer => ReachableServer::fromPayload((array) $server),
                (array) ($payload['mcp_servers'] ?? []),
            )),
            tools: array_values(array_map(
                static fn (mixed $tool): ReachableTool => ReachableTool::fromPayload((array) $tool),
                (array) ($payload['tools'] ?? []),
            )),
        );
    }
}
