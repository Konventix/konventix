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
 * that is not live is kept under `late_reports` (progress reports are dropped) and changes nothing else.
 * A replayed `MATCH_END` for an ended session whose stored result it repeats
 * (the same scores and winner: a webhook retried after Competition's listener
 * threw, or the webhook arriving after the reconcile read the result,
 * D-GOP-34) changes nothing either, but reports the stored result to
 * Competition again, which recognises a redelivery (RUN-06): one result,
 * however often it arrives.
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
        // A chat line changes nothing on the session but its sign of life, so
        // it does not queue behind the row lock the result and the
        // reconcile tick take (#430).
        if ($report->kind === HandlerReportKind::ChatLine) {
            $this->announceChat($session, $report);

            return;
        }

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

            if ($session->state === MatchSessionState::Ended && $this->repeatsStoredResult($result, $report)) {
                $this->announceResult($session, $result['scores'], $result['winner_entrant_id'] ?? null, $result['maps'] ?? [], (string) ($result['reported_at'] ?? $report->occurredAt->toIso8601String()));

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

            $this->announceResult($session, $report->scores, $report->winnerEntrantId, $maps, $report->occurredAt->toIso8601String());

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }
        });
    }

    /**
     * The result goes to Competition after the commit (D-GOP-12).
     *
     * @param  array<string, int>  $scores
     * @param  list<array{name: string, scores: array<string, int>}>  $maps
     */
    private function announceResult(MatchSession $session, array $scores, ?string $winnerEntrantId, array $maps, string $reportedAt): void
    {
        AfterCommit::dispatch(new MatchSessionResultReported(
            matchSessionId: $session->id,
            competitionMatchId: $session->competition_match_id,
            brandId: $session->brand_id,
            scores: $scores,
            winnerEntrantId: $winnerEntrantId,
            maps: $maps,
            reportedAt: $reportedAt,
        ));
    }

    /**
     * Whether a `match_end` says what the session already stored as its
     * result: the same maps won per entrant and the same winner. A desk end
     * (`EndSession`) stores no scores and is never repeated.
     *
     * @param  array<string, mixed>  $result
     *
     * @phpstan-assert-if-true array{scores: array<string, int>, winner_entrant_id?: string|null, maps?: list<array{name: string, scores: array<string, int>}>, reported_at?: string} $result
     */
    private function repeatsStoredResult(array $result, HandlerReport $report): bool
    {
        if ($report->kind !== HandlerReportKind::MatchEnd || ! is_array($result['scores'] ?? null)) {
            return false;
        }

        $stored = array_map(intval(...), $result['scores']);
        $reported = $report->scores;
        ksort($stored);
        ksort($reported);

        return $stored === $reported && ($result['winner_entrant_id'] ?? null) === $report->winnerEntrantId;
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
    private function announceChat(MatchSession $session, HandlerReport $report): void
    {
        // The state is read fresh, without a lock: a line racing the end of
        // the match is either said or dropped, both harmless.
        $session = MatchSession::withoutBrandScope()->findOrFail($session->id);
        $running = in_array($session->state, [MatchSessionState::Live, MatchSessionState::Configuring], true);

        if (! $running || $report->chat === null) {
            ChatLineMetrics::count('in', 'dropped_not_live');

            return;
        }

        if ($session->state === MatchSessionState::Live) {
            $this->touchHandlerSeen($session);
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
     * The sign of life of a chat line as one atomic UPDATE, never backwards.
     * A session that is flagged unhealthy needs its recovery announced, which
     * is `MarkHandlerSeen`'s locked job.
     */
    private function touchHandlerSeen(MatchSession $session): void
    {
        if ($session->unhealthy_since !== null) {
            app(MarkHandlerSeen::class)->handle($session, CarbonImmutable::now());

            return;
        }

        $now = CarbonImmutable::now();

        MatchSession::withoutBrandScope()
            ->whereKey($session->id)
            ->where('state', MatchSessionState::Live->value)
            ->whereNull('unhealthy_since')
            ->where(fn ($query) => $query->whereNull('last_handler_seen_at')->orWhere('last_handler_seen_at', '<', $now))
            ->update(['last_handler_seen_at' => $now, 'handler_misses' => 0]);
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
