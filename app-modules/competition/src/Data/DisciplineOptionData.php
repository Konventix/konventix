<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\Discipline;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A discipline as the competition form offers it: its brand, so the create
 * form can narrow the list to the brand picked, whether it is played in a
 * game and what a game server's result does by default.
 */
#[TypeScript]
final class DisciplineOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandId,
        public readonly int $teamSize,
        public readonly bool $hasGame,
        public readonly string $gameServerResults,
    ) {}

    public static function ofDiscipline(Discipline $discipline): self
    {
        return new self(
            id: (string) $discipline->getKey(),
            name: $discipline->name,
            brandId: $discipline->brand_id,
            teamSize: $discipline->team_size,
            hasGame: $discipline->game_id !== null,
            gameServerResults: $discipline->game_server_results->value,
        );
    }

    /**
     * @param  iterable<Discipline>  $disciplines
     * @return list<self>
     */
    public static function ofDisciplines(iterable $disciplines): array
    {
        $options = [];

        foreach ($disciplines as $discipline) {
            $options[] = self::ofDiscipline($discipline);
        }

        return $options;
    }
}
