<?php

declare(strict_types=1);

namespace Konventix\Competition\Seeding;

use Konventix\Competition\Brackets\Formats\SwissGenerator;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;

/**
 * "What the previous stage is done means" (competition design §7.3/§14,
 * answered by board design §9.3, D-CMP-34): every match of the stage is
 * `finished` or `cancelled` and `CalculateStandings` has run for it — or,
 * for a leaderboard, the organizer closed it.
 *
 * A Swiss stage pairs one round at a time, so "no open match" is not the end
 * of it: it is done once its last round (`total_rounds`, else
 * `ceil(log2 n)`) is played out as well.
 *
 * Escapes `BrandScope` everywhere: the desk runs on the admin host.
 */
final class StageCompletion
{
    public function isDone(Stage $stage): bool
    {
        if ($stage->isLeaderboard()) {
            return $stage->closed_at !== null;
        }

        if (! $stage->isGenerated()) {
            return false;
        }

        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id);

        if ((clone $matches)->whereNotIn('state', [MatchState::Finished->value, MatchState::Cancelled->value])->exists()) {
            return false;
        }

        if ($stage->format === StageFormat::Swiss->value) {
            $total = (int) (($stage->settings ?? [])['total_rounds'] ?? 0)
                ?: SwissGenerator::roundsFor(count($stage->drawn_entrant_ids ?? []));

            if ((int) (clone $matches)->max('round') < $total) {
                return false;
            }
        }

        // A reshuffled Grand Prix plans race r+1 when race r is in, so "no
        // open match" is not the end of it until every race has been drawn.
        if ($stage->isGrandPrix() && (int) (clone $matches)->max('round') < $stage->grandPrixSettings()->races) {
            return false;
        }

        return Standing::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->exists();
    }

    public function previousOf(Stage $stage): ?Stage
    {
        /** @var Stage|null */
        return Stage::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->where('sequence', '<', $stage->sequence)
            ->orderByDesc('sequence')
            ->first();
    }

    public function lastOf(string $brandId, string $competitionId): ?Stage
    {
        /** @var Stage|null */
        return Stage::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('competition_id', $competitionId)
            ->orderByDesc('sequence')
            ->first();
    }
}
