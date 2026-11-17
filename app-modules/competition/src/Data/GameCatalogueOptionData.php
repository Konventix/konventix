<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\GameCatalogueEntry;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A game the discipline editor may pick (ADR-0062). A retired game is
 * offered only to the discipline that already chose it, marked as such.
 * `engine` is for display; what a mode offers is on its `capabilities`
 * (A2, #780).
 */
#[TypeScript]
final class GameCatalogueOptionData extends Data
{
    /**
     * @param  array<int, GameCatalogueModeData>  $modes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $engine,
        public readonly bool $retired,
        #[DataCollectionOf(GameCatalogueModeData::class)]
        public readonly array $modes,
    ) {}

    public static function ofEntry(GameCatalogueEntry $entry): self
    {
        return new self(
            id: $entry->game_id,
            name: $entry->name,
            engine: $entry->engine,
            retired: $entry->retired_at !== null,
            modes: array_map(
                static fn (array $mode): GameCatalogueModeData => new GameCatalogueModeData(
                    key: (string) $mode['key'],
                    name: (string) $mode['name'],
                    teamSize: (int) $mode['teamSize'],
                    capabilities: ModeCapabilities::ofProjected($mode['capabilities'] ?? null),
                ),
                $entry->modes,
            ),
        );
    }
}
