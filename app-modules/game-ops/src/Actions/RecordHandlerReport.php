<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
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
 * that is not live is kept under `late_reports` (progress reports are dropped) and changes nothing else;
 * replaying a `MATCH_END` therefore does nothing a second time.
 * `chat_line` (spec A4.1) is announced as `GameChatReceived` while the session
 * is configuring or live and dropped otherwise; it is never kept under
 * `late_reports`.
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

            if ($report->kind === HandlerReportKind::ChatLine) {
                $this->announceChat($session, $report, $running);

                return;
            }

            if ($session->state !== MatchSessionState::Live) {
                // A progress report of a session that is not live says nothing
                // worth keeping.
                if ($report->kind !== HandlerReportKind::Progress) {
                    $result['late_reports'] = [...($result['late_reports'] ?? []), $report->toArray()];
                    $session->forceFill(['result' => $result])->save();
                }

                return;
            }

            if ($report->kind !== HandlerReportKind::MatchEnd) {
                // The end clears `unhealthy_since` itself: marking the session
                // seen first would announce a recovery right before it ends.
                app(MarkHandlerSeen::class)->handle($session, CarbonImmutable::now());
                $session->refresh();
            }

            if ($report->kind === HandlerReportKind::Progress) {
                return;
            }

            if ($report->kind === HandlerReportKind::MapEnd) {
                // A replayed `MAP_END` must not list its map twice.
                $known = $result['maps'] ?? [];
                $seen = array_map($this->mapKey(...), $known);
                $fresh = array_values(array_filter($report->maps, fn (array $map): bool => ! in_array($this->mapKey($map), $seen, true)));
                $result['maps'] = [...$known, ...$fresh];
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

    /**
     * A kept chat line (spec A4.1): a sign of life like any report while
     * the match is live, then `GameChatReceived` after the commit with the
     * account the SteamID is linked to, if that account is on the match roster, or none. The SteamID never leaves
     * GameOps; the name is cut to 64 and the text to 500. A line of a
     * session that is neither configuring nor live is warm-up noise or comes
     * after the end: dropped and counted, and — unlike other late reports —
     * never kept under `late_reports`, because it is somebody's words.
     */
    private function announceChat(MatchSession $session, HandlerReport $report, bool $running): void
    {
        if (! $running || $report->chat === null) {
            ChatLineMetrics::count('in', 'dropped_not_live');

            return;
        }

        if ($session->state === MatchSessionState::Live) {
            app(MarkHandlerSeen::class)->handle($session, CarbonImmutable::now());
        }

        // Only a person on this match's roster is named: a linked SteamID
        // of someone from another brand (or not playing) shows the in-game
        // name only (#430).
        $roster = $session->memberUserIds();
        $userId = $roster === [] ? null : PlayerGameAccount::query()
            ->where('provider', 'steam')
            ->where('provider_user_id', $report->chat['steam_id64'])
            ->whereIn('user_id', $roster)
            ->value('user_id');

        $name = mb_substr(trim($report->chat['player_name']), 0, 64);

        AfterCommit::dispatch(new GameChatReceived(
            matchId: $session->competition_match_id,
            brandId: $session->brand_id,
            sessionId: $session->id,
            userId: is_string($userId) ? $userId : null,
            playerName: $name !== '' ? $name : 'Player',
            message: mb_substr(trim($report->chat['message']), 0, 500),
            saidAt: $report->occurredAt->format('Y-m-d\TH:i:s.uP'),
        ));

        ChatLineMetrics::count('in', 'relayed');
    }

    /**
     * A finished map's identity: its name and round scores, whatever order
     * the JSON column returns the entrant keys in.
     *
     * @param  array{name: string, scores: array<string, int>}  $map
     */
    private function mapKey(array $map): string
    {
        $scores = $map['scores'];
        ksort($scores);

        return json_encode([$map['name'], $scores], JSON_THROW_ON_ERROR);
    }
}
