<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Enums\MatchCancellationReason;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Models\CompetitionMatch;

/**
 * Takes a match's announcement back (D-GOP-11): clears `announced_at` and
 * emits `MatchCancelled` after commit. A match that was never announced —
 * or was already retracted — gets nothing, so callers need not check.
 *
 * The dispatch is deferred to the commit like every event of this module,
 * and in registration order: a void that retracts and then re-announces
 * sends `MatchCancelled` before `MatchScheduled`.
 */
trait RetractsAnnouncement
{
    private function retractAnnouncement(CompetitionMatch $match, MatchCancellationReason $reason): void
    {
        if ($match->announced_at === null) {
            return;
        }

        $match->forceFill(['announced_at' => null])->save();

        $cancelled = new MatchCancelled(
            matchId: (string) $match->getKey(),
            competitionId: $match->competition_id,
            brandId: $match->brand_id,
            reason: $reason->value,
            cancelledAt: now()->toIso8601String(),
        );

        DB::afterCommit(static function () use ($cancelled): void {
            event($cancelled);
        });
    }
}
