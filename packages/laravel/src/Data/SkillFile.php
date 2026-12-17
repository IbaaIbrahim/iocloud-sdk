<?php

namespace IOCloud\Laravel\Data;

/**
 * One of a skill's supporting files, as the platform lists it: never its bytes
 * (an export returns the whole directory as a zip).
 */
final readonly class SkillFile
{
    public function __construct(
        public string $path,
        public int $size,
        public string $sha256,
        public string $mediaType,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            path: (string) $payload['path'],
            size: (int) $payload['size'],
            sha256: (string) $payload['sha256'],
            mediaType: (string) $payload['media_type'],
        );
    }
}
