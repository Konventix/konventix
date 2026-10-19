<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;

/**
 * GameOps' server is up and the handler took the match (spec §9.4, board
 * design §8.4 point 1): keep the address and password for the players,
 * write `session_live` beside the `started` row, and start the match at the
 * session's own instant. A match somebody started by hand stays as it is.
 *
 * Gated on `competition` for the event's brand (ADR-0003). Ordered and
 * idempotent: the row remembers the deployment and the instant it last
 * heard, an exact redelivery (same deployment, same `startedAt`) projects
 * nothing and writes no second `session_live`, and an event older than the
 * row's `state_at` is dropped. A second session start after a desk retry
 * carries a new deployment and a later instant and earns its own row.
 *
 * `StartMatch` stays a plain Action (spec §9.4 decision in Task 23): the
 * listener calls it as the desk and the match page do. A refusal — the
 * competition is not running, the match was finished meanwhile — is logged
 * and swallowed, because GameOps cannot do anything with it and the
 * projection is already right.
 */
final class ProjectMatchSessionLive
{
    public function handle(MatchSessionLive $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        $match = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereKey($event->competitionMatchId)
            ->first();

        if (! $match instanceof CompetitionMatch) {
            return;
        }

        $liveAt = CarbonImmutable::parse($event->startedAt)->utc();

        $projected = DB::transaction(function () use ($event, $match, $liveAt): bool {
            $server = MatchServer::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->where('match_id', $match->id)
                ->lockForUpdate()
                ->first() ?? new MatchServer;

            // An exact redelivery: nothing to project, but the match may
            // still wait for its start (the first delivery failed after the
            // projection committed).
            if ($server->exists
                && $server->deployment_id === $event->deploymentId
                && $server->live_at?->equalTo($liveAt) === true) {
                return true;
            }

            // Older than what the row last heard: a late event, never a
            // reason to refill a destroyed server or undo a later failure.
            if ($server->state_at !== null && $liveAt->lt($server->state_at)) {
                return false;
            }

            $server->forceFill([
                'brand_id' => $event->brandId,
                'match_id' => $match->id,
                'match_session_id' => $event->matchSessionId,
                'deployment_id' => $event->deploymentId,
                'connect_host' => $event->connectHost,
                'connect_port' => $event->connectPort,
                'tv_port' => $event->tvPort,
                'server_password' => $event->serverPassword,
                'session_state' => 'live',
                'live_at' => $liveAt,
                'state_at' => $liveAt,
            ])->save();

            app(ActionDispatcher::class)->as(Actor::system('competition:session-live'))->dispatch(RecordMatchHistory::class, $match, MatchHistoryKind::SessionLive);

            return true;
        });

        if (! $projected) {
            return;
        }

        if (! in_array($match->state, [MatchState::Pending, MatchState::Scheduled], true)) {
            return;
        }

        try {
            app(ActionDispatcher::class)->as(Actor::system('competition:session-live'))->dispatch(StartMatch::class, $match, null, $liveAt);
        } catch (CompetitionLifecycleException|IllegalMatchStateTransitionException|ResultSubmissionException $exception) {
            Log::warning('GameOps reported a live session for a match Competition could not start.', [
                'match' => $match->id,
                'reason' => $exception::class,
            ]);
        }
    }
}
