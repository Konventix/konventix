<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * One normalised handler event (spec §6.5, D-GOP-12). Every report is a
 * sign of life. `stopped` (TMT2's `MATCH_STOP`) for a live or configuring
 * session fails it with `handler_lost` and returns its server: a stop in
 * TMT2 is a person's decision, the confirmation the reclaim rule asks for
 * after `live` (Spawnpoint guide §4.6). `map_end` appends the finished map
 * to `result.maps`;
 * `match_end` stores `scores`, `winner_entrant_id`, `maps` and
 * `reported_at`, ends the session, reports the result to Competition and
 * returns the server at once (Spawnpoint guide §4.5). A report for a session
 * that is not live is kept under `late_reports` and changes nothing else;
 * replaying a `MATCH_END` therefore does nothing a second time.
 */
final class RecordHandlerReport implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, HandlerReport $report): void
    {
        DB::transaction(function () use ($session, $report): void {
            $session = $this->lockSession($session);
            $result = $session->result ?? [];

            $running = in_array($session->state, [MatchSessionState::Live, MatchSessionState::Configuring], true);

            if ($report->kind === HandlerReportKind::Stopped && $running) {
                $current = $session->currentDeployment();
                app(FailSession::class)->handle($session, FailureReason::HandlerLost, 'The match was stopped in TMT2.');

                if ($current !== null) {
                    app(ReleaseDeployment::class)->handle($current);
                }

                return;
            }

            if ($session->state !== MatchSessionState::Live) {
                $result['late_reports'] = [...($result['late_reports'] ?? []), $report->toArray()];
                $session->forceFill(['result' => $result])->save();

                return;
            }

            app(MarkHandlerSeen::class)->handle($session, CarbonImmutable::now());
            $session->refresh();

            if ($report->kind === HandlerReportKind::Progress) {
                return;
            }

            if ($report->kind === HandlerReportKind::MapEnd) {
                $result['maps'] = [...($result['maps'] ?? []), ...$report->maps];
                $session->forceFill(['result' => $result])->save();

                return;
            }

            $maps = $report->maps !== [] ? $report->maps : ($result['maps'] ?? []);
            $result = [
                ...$result,
                'scores' => $report->scores,
                'winner_entrant_id' => $report->winnerEntrantId,
                'maps' => $maps,
                'reported_at' => $report->occurredAt->toIso8601String(),
            ];

            SessionTransitions::move($session, MatchSessionState::Ended);
            $session->forceFill(['result' => $result, 'ended_at' => CarbonImmutable::now(), 'unhealthy_since' => null])->save();

            AfterCommit::dispatch(new MatchSessionResultReported(
                matchSessionId: $session->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $session->brand_id,
                scores: $report->scores,
                winnerEntrantId: $report->winnerEntrantId,
                maps: $maps,
                reportedAt: $report->occurredAt->toIso8601String(),
            ));

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }
        });
    }
}
