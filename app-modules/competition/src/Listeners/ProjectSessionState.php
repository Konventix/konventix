<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The desk badge (board design §8.4 point 3, spec §9.4): GameOps' failures
 * and its health flag land in `competition_match_servers.session_state`,
 * which `TournamentDesk` puts on `DeskMatchData.sessionState`. A failure
 * also writes `session_failed` to the match's timeline with a note saying
 * what went wrong.
 *
 * A recovery only clears `unhealthy` — it never papers over a failure,
 * which is cleared by the next `MatchSessionLive` (the desk retried and the
 * server came back). The badge also goes on `MatchSessionClosed` (abandon,
 * cancel, reset) and on this module's own `MatchFinished` and `MatchCancelled`
 * (#423). Every event is compared with the row's `match_session_id` as well as
 * its `state_at`. Every change pings the board (`BoardInputChanged`)
 * after commit so the console shows it without a reload; a no-op writes and
 * pings nothing.
 *
 * A failure or an unhealthy flag for a match that is already finished or
 * cancelled is ignored.
 *
 * Ordered by the row's `state_at`: an event older than the instant that set
 * the current state is dropped, and a failure redelivered (same session, same
 * instant, same reason) writes no second timeline row.
 */
final class ProjectSessionState
{
    public function handleFailed(MatchSessionFailed $event): void
    {
        $at = CarbonImmutable::parse($event->failedAt)->utc();

        $this->apply($event->brandId, $event->competitionMatchId, true, function (MatchServer $server, CompetitionMatch $match) use ($event, $at): bool {
            if ($this->isOlderThanRow($server, $at, $event->matchSessionId) || $this->isOver($match)) {
                return false;
            }

            // A redelivery: same session, same instant, same reason. A second
            // failure after a retry differs in at least the instant.
            if ($server->exists
                && $server->match_session_id === $event->matchSessionId
                && $server->state_at?->equalTo($at) === true
                && $server->session_state === $event->reason) {
                return false;
            }

            $server->forceFill([
                'match_session_id' => $event->matchSessionId,
                'session_state' => $event->reason,
                'state_at' => $at,
            ]);

            app(ActionDispatcher::class)->as(Actor::system('competition:session-state'))->dispatch(
                RecordMatchHistory::class,
                $match,
                MatchHistoryKind::SessionFailed,
                new MatchHistoryPayload(note: self::noteFor($event->reason)),
            );

            return true;
        });
    }

    public function handleUnhealthy(SessionUnhealthy $event): void
    {
        $at = CarbonImmutable::parse($event->detectedAt)->utc();

        $this->apply($event->brandId, $event->competitionMatchId, true, function (MatchServer $server, CompetitionMatch $match) use ($event, $at): bool {
            if ($this->isOlderThanRow($server, $at, $event->matchSessionId)
                || $this->isOver($match)
                || ! in_array($server->session_state, [null, 'live'], true)) {
                return false;
            }

            $server->forceFill(['match_session_id' => $event->matchSessionId, 'session_state' => 'unhealthy', 'state_at' => $at]);

            return true;
        });
    }

    public function handleRecovered(SessionRecovered $event): void
    {
        $at = CarbonImmutable::parse($event->recoveredAt)->utc();

        // No row, nothing to recover: never insert an empty one.
        $this->apply($event->brandId, $event->competitionMatchId, false, function (MatchServer $server) use ($event, $at): bool {
            if ($this->isOlderThanRow($server, $at, $event->matchSessionId)) {
                return false;
            }

            if ($server->session_state === 'unhealthy') {
                $server->forceFill(['session_state' => 'live', 'state_at' => $at]);

                return true;
            }

            // Healthy as of `$at`: remembered quietly, so an `unhealthy`
            // that was detected earlier and arrives later does not stick.
            // Never touches a failure, which only the next live start clears.
            if ($server->session_state === 'live') {
                $server->forceFill(['state_at' => $at]);
            }

            return false;
        });
    }

    /**
     * GameOps stopped automating the session — abandoned, retracted or reset
     * (#423): whatever badge it carried goes. Only the session the row
     * belongs to may clear it; a late close of an earlier session leaves a
     * newer session's badge alone.
     */
    public function handleClosed(MatchSessionClosed $event): void
    {
        $this->clear($event->brandId, $event->competitionMatchId, CarbonImmutable::parse($event->at)->utc(), $event->matchSessionId);
    }

    /**
     * A finished match drops its badge (#423): the timeline keeps what
     * happened. A failure of a session that GameOps announces *after* the
     * finish for a match it never reported on cannot be recognised without a
     * row, and GameOps emits its failures before the result, so none is
     * expected.
     */
    public function handleFinished(MatchFinished $event): void
    {
        $this->clear($event->brandId, $event->matchId, CarbonImmutable::parse($event->finishedAt)->utc(), null);
    }

    public function handleCancelled(MatchCancelled $event): void
    {
        $this->clear($event->brandId, $event->matchId, CarbonImmutable::parse($event->cancelledAt)->utc(), null);
    }

    /**
     * Clears `session_state` and stamps `state_at`, so a late older
     * `Failed`/`Unhealthy` cannot re-badge. Stamps even when there was
     * nothing visible to clear (a row with no state), for the same reason;
     * pings the board only when a badge went away. Never inserts a row.
     */
    private function clear(string $brandId, string $matchId, CarbonImmutable $at, ?string $sessionId): void
    {
        $this->apply($brandId, $matchId, false, function (MatchServer $server) use ($at, $sessionId): bool {
            if ($sessionId !== null && $server->match_session_id !== null && $server->match_session_id !== $sessionId) {
                return false;
            }

            if ($server->state_at !== null && $at->lt($server->state_at)) {
                return false;
            }

            $wasVisible = $server->session_state !== null;

            $server->forceFill(['session_state' => null, 'state_at' => $at]);

            return $wasVisible;
        });
    }

    /**
     * The timeline note for a failure reason, in the words the desk reads.
     * Unknown reasons — a GameOps release ahead of this one — still get a
     * row, with no note.
     */
    public static function noteFor(string $reason): ?string
    {
        if (! MatchServer::isFailureState($reason)) {
            return null;
        }

        $note = match ($reason) {
            'provisioning_failed' => __('No game server could be allocated.'),
            'configure_failed' => __('The match could not be set up on the game server.'),
            'missing_game_accounts' => __('Some players have no linked Steam account.'),
            'lease_expired' => __('The game server\'s time ran out.'),
            'server_lost' => __('The game server was lost during the match.'),
            'handler_lost' => __('The match tracker stopped or lost the match.'),
            default => null,
        };

        // `__()` may answer an array for a key that names a group.
        return is_string($note) ? $note : null;
    }

    /**
     * A finished or cancelled match has no automation left to badge: a
     * failure or health flag that arrives after the result is late news.
     */
    private function isOver(CompetitionMatch $match): bool
    {
        return in_array($match->state, [MatchState::Finished, MatchState::Cancelled], true);
    }

    /**
     * An event older than the instant the row's state was set: a late one.
     * An event at exactly that instant still applies — unless it comes from
     * another session than the row's (#423): after a replay the old session's
     * late event must not win a tie against the new one's.
     */
    private function isOlderThanRow(MatchServer $server, CarbonImmutable $at, string $sessionId): bool
    {
        if ($server->state_at === null) {
            return false;
        }

        if ($at->lt($server->state_at)) {
            return true;
        }

        return $at->equalTo($server->state_at)
            && $server->match_session_id !== null
            && $server->match_session_id !== $sessionId;
    }

    /**
     * Applies `$change` to the match's row under its lock. `$change` returns
     * whether the badge changed (the board is pinged only then); whatever it
     * set on the model is saved if anything is dirty, so a no-op writes
     * nothing.
     *
     * @param  callable(MatchServer, CompetitionMatch): bool  $change
     */
    private function apply(string $brandId, string $matchId, bool $createIfMissing, callable $change): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $brandId)) {
            return;
        }

        $match = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($matchId)
            ->first();

        if (! $match instanceof CompetitionMatch) {
            return;
        }

        $visible = DB::transaction(function () use ($brandId, $match, $createIfMissing, $change): bool {
            $server = MatchServer::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('match_id', $match->id)
                ->lockForUpdate()
                ->first();

            if (! $server instanceof MatchServer) {
                if (! $createIfMissing) {
                    return false;
                }

                $server = new MatchServer;
                $server->forceFill(['brand_id' => $brandId, 'match_id' => $match->id]);
            }

            $visible = $change($server, $match);

            if (! $server->exists || $server->isDirty()) {
                $server->save();
            }

            return $visible;
        });

        if (! $visible) {
            return;
        }

        $eventId = Competition::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($match->competition_id)
            ->value('event_id');

        if (is_string($eventId)) {
            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged(brandId: $brandId, eventId: $eventId));
            });
        }
    }
}
