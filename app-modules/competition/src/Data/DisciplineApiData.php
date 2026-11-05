<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\LinkedProvider;
use Konventix\Competition\Models\Discipline;
use Spatie\LaravelData\Data;

/**
 * A discipline as the token API answers it (#666): its id and every field of
 * `DisciplineData`, so what a read returns can be edited and sent back.
 */
final class DisciplineApiData extends Data
{
    /**
     * @param  list<string>|null  $mapPool
     */
    public function __construct(
        public readonly string $id,
        public readonly DisciplineKind $kind,
        public readonly string $name,
        public readonly string $slug,
        public readonly int $teamSize,
        public readonly int $avgMatchMinutes,
        public readonly bool $allowDraws,
        public readonly ?string $gameId,
        public readonly ?LinkedProvider $requiresLinkedProvider,
        public readonly ?string $gameMode,
        public readonly ?array $mapPool,
        public readonly GameServerResultMode $gameServerResults,
    ) {}

    public static function ofDiscipline(Discipline $discipline): self
    {
        return new self(
            id: (string) $discipline->getKey(),
            kind: $discipline->kind,
            name: $discipline->name,
            slug: $discipline->slug,
            teamSize: $discipline->team_size,
            avgMatchMinutes: $discipline->avg_match_minutes,
            allowDraws: $discipline->allow_draws,
            gameId: $discipline->game_id,
            requiresLinkedProvider: $discipline->requires_linked_provider,
            gameMode: $discipline->game_mode,
            mapPool: $discipline->map_pool,
            gameServerResults: $discipline->game_server_results,
        );
    }
}
