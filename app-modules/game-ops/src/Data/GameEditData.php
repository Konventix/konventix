<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The game editor's props (design §11 "Games"): the game and its modes in
 * the order the editor shows them, each mode in the shape the form sends
 * back (`GameModeInput`).
 */
#[TypeScript]
final class GameEditData extends Data
{
    /**
     * @param  array<int, GameModeInput>  $modes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $name,
        public readonly string $slug,
        public readonly GameEngine $engine,
        public readonly ?string $iconMediaId,
        public readonly bool $isActive,
        public readonly ?string $clientVersion,
        #[DataCollectionOf(GameModeInput::class)]
        public readonly array $modes,
    ) {}

    public static function ofModel(Game $game, string $brandName): self
    {
        $modes = GameMode::withoutBrandScope()
            ->where('game_id', $game->getKey())
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (GameMode $mode): GameModeInput => GameModeInput::ofModel($mode))
            ->values()
            ->all();

        return new self(
            id: (string) $game->getKey(),
            brandId: $game->brand_id,
            brandName: $brandName,
            name: $game->name,
            slug: $game->slug,
            engine: $game->engine,
            iconMediaId: $game->icon_media_id,
            isActive: $game->is_active,
            clientVersion: $game->client_version,
            modes: $modes,
        );
    }
}
