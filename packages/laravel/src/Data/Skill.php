<?php

namespace IOCloud\Laravel\Data;

use DateTimeImmutable;

/**
 * An Agent Skills directory stored on the platform: its `SKILL.md` fields and its
 * files by path.
 *
 * `scope` is `'tenant'` for a workspace's skill, which every run of its users
 * sees, and `'user'` for one user's own. `instructions` is the `SKILL.md` body.
 * `frontmatter` holds every other `SKILL.md` field, such as Claude Code's
 * `user-invocable` and `disable-model-invocation`. `status` is `'active'` or
 * `'disabled'`; a disabled skill is neither listed to runs nor loaded.
 */
final readonly class Skill
{
    /**
     * @param array<string, string> $metadata
     * @param list<string> $allowedTools
     * @param list<string> $disallowedTools
     * @param array<string, mixed> $frontmatter
     * @param list<SkillFile> $files
     */
    public function __construct(
        public string $uuid,
        public string $scope,
        public string $name,
        public string $description,
        public string $instructions,
        public ?string $license,
        public ?string $compatibility,
        public array $metadata,
        public array $allowedTools,
        public array $disallowedTools,
        public array $frontmatter,
        public string $status,
        public ?string $applicationUuid,
        public array $files,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $license = $payload['license'] ?? null;
        $compatibility = $payload['compatibility'] ?? null;
        $application = $payload['application_uuid'] ?? null;

        return new self(
            uuid: (string) $payload['uuid'],
            scope: (string) $payload['scope'],
            name: (string) $payload['name'],
            description: (string) $payload['description'],
            instructions: (string) ($payload['instructions'] ?? ''),
            license: $license === null ? null : (string) $license,
            compatibility: $compatibility === null ? null : (string) $compatibility,
            metadata: array_map('strval', (array) ($payload['metadata'] ?? [])),
            allowedTools: array_values(array_map('strval', (array) ($payload['allowed_tools'] ?? []))),
            disallowedTools: array_values(array_map('strval', (array) ($payload['disallowed_tools'] ?? []))),
            frontmatter: (array) ($payload['frontmatter'] ?? []),
            status: (string) $payload['status'],
            applicationUuid: $application === null ? null : (string) $application,
            files: array_values(array_map(
                static fn (mixed $file): SkillFile => SkillFile::fromPayload((array) $file),
                (array) ($payload['files'] ?? []),
            )),
            createdAt: new DateTimeImmutable((string) $payload['created_at']),
            updatedAt: new DateTimeImmutable((string) $payload['updated_at']),
        );
    }
}
