<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Throwable;

/**
 * `sides_confirm`'s clock (spec A8): a game-server report both sides have
 * not confirmed within the competition's `game_server_confirm_minutes`
 * (default 10) goes to the desk's queue — `escalated_at` and a
 * `server_result_escalated` history entry. Nothing is recorded (operator,
 * 2026-10-05). Run every minute by `competition:signup-tick`.
 *
 * Idempotent on the report id: under the competition and match locks (the
 * order every result Action takes) the report is re-read, and one that is
 * gone (recorded, replaced, rejected) or already escalated is left alone —
 * so a confirmation and the tick at the same moment record at most once.
 * A report whose match is no longer `scheduled`/`live` (cancelled, or
 * closed another way) is dropped instead: there is nothing left to confirm,
 * and a dead match does not belong in the desk's queue. A disputed match is
 * skipped: the dispute is already the desk's, and the server's report is not
 * escalated separately. A dropped report is logged with its ids.
 *
 * Each report is handled on its own: one that throws is reported and the
 * pass goes on with the rest (final review M6).
 *
 * An inner Action (ADR-0015 step 4, R22): its outer Actions call it with
 * `->handle()`; a listener or command dispatches it as a named system actor;
 * no person may dispatch it (`SystemOnly`).
 */
final class EscalateServerResults implements AuthorizesRows, AuthorizingAction
{
    use GuardsCompetitionLifecycle;
    use SystemOnly;

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    /**
     * @param  (Closure(string): bool)|null  $brandIsActive  the module gate per brand id
     * @return int how many reports went to the desk
     */
    public function handle(CarbonInterface $now, ?Closure $brandIsActive = null): int
    {
        $candidates = MatchResultReport::withoutBrandScope()
            ->where('source', ReportSource::GameServer->value)
            ->whereNull('superseded_at')
            ->whereNull('escalated_at')
            ->where('created_at', '<=', $now->copy()->subMinute())
            ->orderBy('created_at')
            ->get();

        $moved = 0;

        foreach ($candidates as $candidate) {
            if ($brandIsActive !== null && ! $brandIsActive($candidate->brand_id)) {
                continue;
            }

            // One report that cannot be escalated (a transient database
            // error, say) must not stop the pass: it is reported and the
            // next report goes on; the next tick tries this one again.
            try {
                if ($this->escalate($candidate, $now)) {
                    $moved++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $moved;
    }

    private function escalate(MatchResultReport $candidate, CarbonInterface $now): bool
    {
        return DB::transaction(function () use ($candidate, $now): bool {
            /** @var CompetitionMatch|null $match */
            $match = CompetitionMatch::withoutBrandScope()->whereKey($candidate->competition_match_id)->first();

            if ($match === null) {
                return false;
            }

            $this->lockMatch($match);

            /** @var MatchResultReport|null $report */
            $report = MatchResultReport::withoutBrandScope()->whereKey($candidate->id)->lockForUpdate()->first();

            if ($report === null || $report->escalated_at !== null) {
                return false;
            }

            // A match that closed without this result (cancelled, or
            // finished another way) has nothing left for the sides or the
            // desk to confirm: the report is dropped, not escalated. Its
            // `server_result_pending` entry stays on the timeline.
            if (! in_array($match->state, [MatchState::Scheduled, MatchState::Live], true)) {
                $report->delete();

                Log::info('Dropped a game-server result: its match is no longer open.', [
                    'report_id' => $report->id,
                    'match_id' => $match->id,
                    'competition_id' => $match->competition_id,
                    'state' => $match->state->value,
                ]);

                return false;
            }

            // A disputed match is already on the desk with the sides' own
            // claims; the server's report waits beside it and is not
            // escalated separately. The next tick looks again once the
            // dispute is resolved (the match is then finished and the report
            // dropped above).
            if ($match->isDisputed()) {
                return false;
            }

            $minutes = max(1, (int) Competition::withoutBrandScope()->whereKey($match->competition_id)->value('game_server_confirm_minutes'));

            if ($report->created_at === null || $report->created_at->greaterThan($now->copy()->subMinutes($minutes))) {
                return false;
            }

            $report->forceFill(['escalated_at' => $now])->save();

            $this->history->handle(
                $match,
                MatchHistoryKind::ServerResultEscalated,
                new MatchHistoryPayload(scores: $report->normalisedScores()),
            );

            return true;
        });
    }
}
