<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the games list (design §11 "Games").
 */
#[TypeScript]
final class GameRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandName,
        public readonly string $name,
        public readonly string $slug,
        public readonly GameEngine $engine,
        public readonly bool $isActive,
        public readonly ?string $clientVersion,
        public readonly int $modeCount,
    ) {}

    /**
     * @param  array<string, string>  $brandNames  brand ULID => name
     */
    public static function ofModel(Game $game, array $brandNames): self
    {
        return new self(
            id: (string) $game->getKey(),
            brandName: $brandNames[$game->brand_id] ?? '—',
            name: $game->name,
            slug: $game->slug,
            engine: $game->engine,
            isActive: $game->is_active,
            clientVersion: $game->client_version,
            modeCount: (int) ($game->getAttributes()['modes_count'] ?? 0),
        );
    }
}
