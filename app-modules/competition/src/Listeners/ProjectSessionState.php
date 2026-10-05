<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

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
 * after commit so the console shows it without a reload.
 */
final class ProjectSessionState
{
    public function handleFailed(MatchSessionFailed $event): void
    {
        $this->apply($event->brandId, $event->competitionMatchId, function (MatchServer $server, CompetitionMatch $match) use ($event): void {
            $server->forceFill(['session_state' => $event->reason])->save();

            app(RecordMatchHistory::class)->handle(
                $match,
                MatchHistoryKind::SessionFailed,
                new MatchHistoryPayload(note: self::noteFor($event->reason)),
            );
        });
    }

    public function handleUnhealthy(SessionUnhealthy $event): void
    {
        $this->apply($event->brandId, $event->competitionMatchId, function (MatchServer $server): void {
            if (in_array($server->session_state, [null, 'live'], true)) {
                $server->forceFill(['session_state' => 'unhealthy'])->save();
            }
        });
    }

    public function handleRecovered(SessionRecovered $event): void
    {
        $this->apply($event->brandId, $event->competitionMatchId, function (MatchServer $server): void {
            if ($server->session_state === 'unhealthy') {
                $server->forceFill(['session_state' => 'live'])->save();
            }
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
     * @param  callable(MatchServer, CompetitionMatch): void  $change
     */
    private function apply(string $brandId, string $matchId, callable $change): void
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

        DB::transaction(function () use ($brandId, $match, $change): void {
            $server = MatchServer::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('match_id', $match->id)
                ->lockForUpdate()
                ->first();

            if (! $server instanceof MatchServer) {
                $server = new MatchServer;
                $server->forceFill(['brand_id' => $brandId, 'match_id' => $match->id]);
            }

            $change($server, $match);

            if (! $server->exists) {
                $server->save();
            }
        });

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
