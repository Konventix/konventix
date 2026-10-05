<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\GameMode;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One mode of the game form (design §4.1), also the editor's read shape.
 * `id` is null for a mode the form adds. The template is a Spawnpoint
 * resource name (RFC 1123 label, its `ResourceName`); the TTL bounds are
 * Spawnpoint's `TTLSeconds` (60 to 604800), the template's own maximum is
 * clamped at lease time (slice 3).
 */
#[TypeScript]
final class GameModeInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(64), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $key,
        #[Required, StringType, Max(120)]
        public readonly string $name,
        #[Required, IntegerType, Min(1), Max(64)]
        public readonly int $teamSize,
        #[Required, StringType, Max(63), Regex('/^[a-z0-9]([-a-z0-9]*[a-z0-9])?$/')]
        public readonly string $spawnpointTemplate,
        #[Required, IntegerType, Min(60), Max(604800)]
        public readonly int $ttlSeconds,
        #[Required, IntegerType, Min(0), Max(240)]
        public readonly int $leadMinutes,
        #[Nullable, Ulid]
        public readonly ?string $id = null,
    ) {}

    public static function ofModel(GameMode $mode): self
    {
        return new self(
            key: $mode->key,
            name: $mode->name,
            teamSize: $mode->team_size,
            spawnpointTemplate: $mode->spawnpoint_template,
            ttlSeconds: $mode->ttl_seconds,
            leadMinutes: $mode->lead_minutes,
            id: (string) $mode->getKey(),
        );
    }
}
