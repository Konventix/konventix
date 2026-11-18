<?php

declare(strict_types=1);

namespace Konventix\Competition\Seeding;

use Konventix\Competition\Brackets\Formats\SwissGenerator;
use Konventix\Competition\Data\DeskSwissData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;

/**
 * Where a Swiss stage stands between its rounds (#792).
 *
 * One reading shared by the three things that need it, so they cannot
 * disagree: `PairNextSwissRound` refuses on it, `StageCompletion` ends the
 * stage on it, and the desk explains a disabled button with it. The round
 * count is the configured `total_rounds`, else `ceil(log2 n)` of the field the
 * stage was drawn from — the drawn field, not the round-one matches, because
 * an odd field leaves its bye out of every match and would round the count down.
 *
 * Escapes `BrandScope`: the desk and the token API run without a brand.
 */
final class SwissRounds
{
    public function totalRounds(Stage $stage): int
    {
        $configured = (int) (($stage->settings ?? [])['total_rounds'] ?? 0);

        // The field it was *drawn* from: a late entrant (#793, D-CMP-69) does
        // not add a round in the middle of the event.
        return $configured > 0
            ? $configured
            : SwissGenerator::roundsFor(count($stage->drawn_entrant_ids ?? []) - count($stage->entry_rounds ?? []));
    }

    public function progress(Stage $stage): DeskSwissData
    {
        $total = $this->totalRounds($stage);

        if ($stage->format !== StageFormat::Swiss->value || ! $stage->isGenerated()) {
            return new DeskSwissData(round: 0, totalRounds: $total, canPair: false, reason: $stage->format === StageFormat::Swiss->value ? 'not_drawn' : null);
        }

        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id);

        $round = (int) (clone $matches)->max('round');

        $open = (clone $matches)
            ->where('round', $round)
            ->where('state', '!=', MatchState::Finished->value)
            ->count();

        $reason = match (true) {
            $round === 0 => 'not_drawn',
            $open > 0 => 'round_open',
            $round >= $total => 'last_round_played',
            default => null,
        };

        // The same two limits `SwissLateEntry::refusal()` words (#793).
        $limit = SwissLateEntry::untilRound($stage);
        $lateReason = SwissLateEntry::reason($limit, $round + 1, $total);

        return new DeskSwissData(
            round: $round,
            totalRounds: $total,
            canPair: $reason === null,
            reason: $reason,
            openMatches: $open,
            lateEntryUntil: $limit,
            lateEntryOpen: $lateReason === null,
            lateEntryNextRound: $round + 1,
            lateEntryReason: $lateReason,
        );
    }
}
