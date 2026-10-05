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
use Konventix\Platform\Modules\ModuleGate;

/**
 * GameOps' server is up and the handler took the match (spec §9.4, board
 * design §8.4 point 1): keep the address and password for the players,
 * write `session_live` beside the `started` row, and start the match at the
 * session's own instant. A match somebody started by hand stays as it is.
 *
 * Gated on `competition` for the event's brand (ADR-0003). Idempotent: the
 * same event twice upserts the same row and writes `session_live` once —
 * a redelivery carries the same `startedAt`; a second session start (after
 * a desk retry) carries a new one and earns its own row.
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

        DB::transaction(function () use ($event, $match, $liveAt): void {
            $server = MatchServer::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->where('match_id', $match->id)
                ->lockForUpdate()
                ->first() ?? new MatchServer;

            $heardBefore = $server->exists && $server->live_at?->equalTo($liveAt) === true;

            $server->forceFill([
                'brand_id' => $event->brandId,
                'match_id' => $match->id,
                'connect_host' => $event->connectHost,
                'connect_port' => $event->connectPort,
                'tv_port' => $event->tvPort,
                'server_password' => $event->serverPassword,
                'session_state' => 'live',
                'live_at' => $liveAt,
            ])->save();

            if (! $heardBefore) {
                app(RecordMatchHistory::class)->handle($match, MatchHistoryKind::SessionLive);
            }
        });

        if (! in_array($match->state, [MatchState::Pending, MatchState::Scheduled], true)) {
            return;
        }

        try {
            app(StartMatch::class)->handle($match, null, $liveAt);
        } catch (CompetitionLifecycleException|IllegalMatchStateTransitionException|ResultSubmissionException $exception) {
            Log::warning('GameOps reported a live session for a match Competition could not start.', [
                'match' => $match->id,
                'reason' => $exception::class,
            ]);
        }
    }
}
