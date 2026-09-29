<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchSlot;

/**
 * Starts a match (board design §4.4, D-CMP-29): `scheduled` — or `pending`
 * with both sides, when the desk starts an untimed match — becomes `live`,
 * `started_at` is stamped and a `started` history row names who did it.
 *
 * Callers: the desk and the board's Tree tab (`ManageSchedule`), a member of
 * either side on the match page, later GameOps' `MatchSessionLive` listener
 * with the session's own `$at`.
 *
 * **Starting twice is a no-op, not an error**: two sides pressing the button
 * at once is the normal case. The second call returns the live match
 * untouched and writes nothing.
 *
 * Refused: a bye or a slot still to come, a finished or cancelled match, a
 * disputed match, and any competition that is not `SignupClosed`/`Running`.
 */
final class StartMatch
{
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    public function handle(
        CompetitionMatch $match,
        ?string $startedByUserId = null,
        ?CarbonInterface $at = null,
    ): CompetitionMatch {
        return DB::transaction(function () use ($match, $startedByUserId, $at): CompetitionMatch {
            $competition = $this->lockedCompetition($match->competition_id);

            if (! in_array($competition->status, [CompetitionStatus::SignupClosed, CompetitionStatus::Running], true)) {
                throw CompetitionLifecycleException::notPlaying($competition->id, $competition->status);
            }

            $this->rereadMatchUnderLock($match);

            if ($match->state === MatchState::Live) {
                return $match;
            }

            if (! in_array($match->state, [MatchState::Pending, MatchState::Scheduled], true)) {
                throw IllegalMatchStateTransitionException::forTransition($match, MatchState::Live);
            }

            if ($match->isDisputed()) {
                throw ResultSubmissionException::cannotStart($match->id, 'disputed');
            }

            $sides = MatchSlot::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->whereNotNull('entrant_id')
                ->count();

            if ($sides < 2) {
                throw ResultSubmissionException::cannotStart($match->id, $sides === 1 ? 'bye' : 'side');
            }

            $startedAt = $at ?? now();

            $match->forceFill(['state' => MatchState::Live, 'started_at' => $startedAt])->save();

            $this->history->handle($match, MatchHistoryKind::Started, null, $startedByUserId);

            $started = new MatchStarted(
                matchId: $match->id,
                competitionId: $competition->id,
                eventId: $competition->event_id,
                brandId: $match->brand_id,
                startedAt: $startedAt->toIso8601String(),
            );

            DB::afterCommit(static function () use ($started): void {
                event($started);
            });

            return $match->refresh();
        });
    }
}
