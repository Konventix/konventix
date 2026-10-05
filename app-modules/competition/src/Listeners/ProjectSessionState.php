<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\SessionRecovered;
use Konventix\GameOps\Events\SessionUnhealthy;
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
 * server came back). Every change pings the board (`BoardInputChanged`)
 * after commit so the console shows it without a reload; a no-op writes and
 * pings nothing.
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
            if ($this->isOlderThanRow($server, $at)) {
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

            app(RecordMatchHistory::class)->handle(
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

        $this->apply($event->brandId, $event->competitionMatchId, true, function (MatchServer $server) use ($at): bool {
            if ($this->isOlderThanRow($server, $at) || ! in_array($server->session_state, [null, 'live'], true)) {
                return false;
            }

            $server->forceFill(['session_state' => 'unhealthy', 'state_at' => $at]);

            return true;
        });
    }

    public function handleRecovered(SessionRecovered $event): void
    {
        $at = CarbonImmutable::parse($event->recoveredAt)->utc();

        // No row, nothing to recover: never insert an empty one.
        $this->apply($event->brandId, $event->competitionMatchId, false, function (MatchServer $server) use ($at): bool {
            if ($this->isOlderThanRow($server, $at)) {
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
     * The timeline note for a failure reason, in the words the desk reads.
     * Unknown reasons — a GameOps release ahead of this one — still get a
     * row, with no note.
     */
    public static function noteFor(string $reason): ?string
    {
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
     * An event older than the instant the row's state was set: a late one.
     * An event at exactly that instant still applies.
     */
    private function isOlderThanRow(MatchServer $server, CarbonImmutable $at): bool
    {
        return $server->state_at !== null && $at->lt($server->state_at);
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
