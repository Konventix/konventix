<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\LinkedProvider;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Spatie\LaravelData\Data;

/**
 * A discipline as the token API answers it (#666): its id and every field of
 * `DisciplineData`, so what a read returns can be edited and sent back.
 *
 * `warnings` are the console's soft hints, never refusals (D-GOP-31, #780):
 * a signup rule weaker than the account the game mode places players by
 * stays saveable (walk-ins, "Set up anyway"), and says so. Empty when there
 * is nothing to say; read-only, ignored when sent back.
 */
final class DisciplineApiData extends Data
{
    /**
     * @param  list<string>|null  $mapPool
     * @param  list<string>  $warnings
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
        public readonly array $warnings = [],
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
            warnings: self::warningsFor($discipline),
        );
    }

    /**
     * @return list<string>
     */
    private static function warningsFor(Discipline $discipline): array
    {
        $account = GameCatalogueEntry::capabilitiesFor($discipline->brand_id, $discipline->game_id, $discipline->game_mode)->requiredAccount;

        if ($account === null || $discipline->requires_linked_provider?->value === $account) {
            return [];
        }

        return [__('The game places players by their :provider account. Players without one can still enter; the desk then has to start their match with "Set up anyway".', [
            'provider' => LinkedProvider::tryFrom($account)?->label() ?? $account,
        ])];
    }
}
