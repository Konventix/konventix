<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A discipline as the competition form offers it: its brand, so the create
 * form can narrow the list to the brand picked, whether its game mode
 * reports results from a server (the mode's published capability, A2 #780;
 * was "has a game id") and what a game server's result does by default.
 */
#[TypeScript]
final class DisciplineOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandId,
        public readonly int $teamSize,
        public readonly bool $reportsResults,
        public readonly string $gameServerResults,
    ) {}

    public static function ofDiscipline(Discipline $discipline, ?GameCatalogueEntry $entry = null): self
    {
        $entry ??= $discipline->game_id === null ? null : GameCatalogueEntry::withoutBrandScope()
            ->forBrand($discipline->brand_id)
            ->where('game_id', $discipline->game_id)
            ->first();

        return new self(
            id: (string) $discipline->getKey(),
            name: $discipline->name,
            brandId: $discipline->brand_id,
            teamSize: $discipline->team_size,
            reportsResults: $entry instanceof GameCatalogueEntry
                && $entry->brand_id === $discipline->brand_id
                && $entry->capabilities($discipline->game_mode)->reportsResults,
            gameServerResults: $discipline->game_server_results->value,
        );
    }

    /**
     * @param  iterable<Discipline>  $disciplines
     * @return list<self>
     */
    public static function ofDisciplines(iterable $disciplines): array
    {
        $disciplines = is_array($disciplines) ? $disciplines : iterator_to_array($disciplines, false);
        $gameIds = array_values(array_unique(array_filter(array_map(
            static fn (Discipline $discipline): ?string => $discipline->game_id,
            $disciplines,
        ))));
        $entries = GameCatalogueEntry::withoutBrandScope()->whereIn('game_id', $gameIds)->get()->keyBy('game_id');

        $options = [];

        foreach ($disciplines as $discipline) {
            $entry = $discipline->game_id === null ? null : $entries->get($discipline->game_id);
            $options[] = self::ofDiscipline($discipline, $entry instanceof GameCatalogueEntry ? $entry : null);
        }

        return $options;
    }
}
