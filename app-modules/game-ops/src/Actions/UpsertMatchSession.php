<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionSnapshot;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * `MatchScheduled` → one session per match (spec §6.1). Competition
 * re-emits the event on a reschedule, on the last slot filling and after a
 * void, and consumers upsert on `match_id`; so must this.
 *
 * - A game on the `manual` engine (D-GOP-28): no session, silently.
 * - Unknown or retired game or mode for the event's brand (a game id of
 *   another brand counts as unknown): ignored with a warning (the "no
 *   automation" state; the desk sees no session).
 * - In both cases an open session of an earlier announcement is retracted
 *   (C1, #784, `RetractMatchSession`): it would otherwise lease and start the
 *   match on data that is gone.
 * - New: inserted `ON CONFLICT DO NOTHING` on the unique match id, then read
 *   under lock: a duplicate or concurrent delivery can never make a second
 *   row or a unique-violation 500 (Review Focus 1).
 * - Existing: the whole snapshot is refreshed while no TMT2 match exists
 *   (waiting, provisioning, failed); in configuring and live only the sides
 *   are, so a running match is never touched (a side change there is a desk
 *   matter, and Competition retracts with `MatchCancelled` when it removes a
 *   side).
 * - Terminal: reopened for the next attempt (void-and-replay).
 * - A map pool that cannot carry the best-of, or a match without exactly two
 *   sides (#424), the engine's rules (`EngineDefinition::problemsWith()`,
 *   A1), fails a waiting session at once. A session that failed
 *   that way at announce time, before ever holding a server, returns to
 *   waiting when the match is announced again with a snapshot that carries
 *   the match; announced again with a different problem it stays failed and
 *   its detail is refreshed to the new text.
 */
final class UpsertMatchSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(SessionSnapshot $snapshot): ?MatchSession
    {
        $game = Game::withoutBrandScope()->forBrand($snapshot->brandId)->whereKey($snapshot->gameId)->where('is_active', true)->first();
        $mode = $game === null
            ? null
            : GameMode::withoutBrandScope()->forBrand($snapshot->brandId)->where('game_id', $game->id)->where('key', $snapshot->gameMode)->first();

        if ($game === null || $mode === null) {
            Log::warning('GameOps ignored a scheduled match whose game or mode is unknown or retired for the brand.', [
                'competition_match_id' => $snapshot->competitionMatchId,
                'game_id' => $snapshot->gameId,
                'game_mode' => $snapshot->gameMode,
            ]);

            $this->retract($snapshot, $game === null ? RetractMatchSession::GAME_UNUSABLE : RetractMatchSession::MODE_GONE);

            return null;
        }

        // A game without server control (D-GOP-28), or a mode without
        // provisioning (A5, D-GOP-32), gets no session at all: its matches are
        // played by hand, the desk sees nothing to start or attach.
        if (! $game->engine->controlsServers() || ! $mode->provisioning->provisions()) {
            $this->retract($snapshot, RetractMatchSession::PLAYED_BY_HAND);

            return null;
        }

        return DB::transaction(function () use ($snapshot, $game, $mode): MatchSession {
            $this->insertIfMissing($snapshot, $game, $mode);

            /** @var MatchSession $session */
            $session = MatchSession::withoutBrandScope()
                ->where('competition_match_id', $snapshot->competitionMatchId)
                ->lockForUpdate()
                ->firstOrFail();

            $reopened = $session->state->isTerminal();

            if ($reopened) {
                SessionTransitions::reopen($session);
            }

            $this->refresh($session, $snapshot, $game, $mode, $reopened);

            $problem = $session->engine->definition()->problemsWith($snapshot);

            if ($problem === null && $this->failedAtAnnounce($session)) {
                SessionTransitions::move($session, MatchSessionState::Waiting);
                $session->forceFill(['failure_reason' => null, 'failure_detail' => null, 'failed_at' => null]);

                // The failure the desk badge shows is over (#423).
                AfterCommit::dispatch(new MatchSessionClosed(
                    matchSessionId: $session->id,
                    competitionMatchId: $session->competition_match_id,
                    brandId: $session->brand_id,
                    reason: MatchSessionClosed::RESET,
                    at: now()->toIso8601String(),
                ));
            }

            if ($problem !== null && $this->failedAtAnnounce($session) && $session->failure_detail !== $problem) {
                $session->forceFill(['failure_detail' => $problem]);
            }

            $session->save();

            if ($problem !== null && $session->state === MatchSessionState::Waiting) {
                app(FailSession::class)->handle($session, FailureReason::ConfigureFailed, $problem);
            }

            return $session->refresh();
        });
    }

    /**
     * The whole snapshot while no TMT2 match exists (waiting, provisioning,
     * failed); only the sides once one may (configuring, live), because the
     * running match was built from the rest (spec §6.1).
     *
     * The engine stays the one the session was set up for (A3, #781). It is
     * taken from the game again only where nothing runs on the old one yet
     * and the session starts over: a reopened attempt, or a match moved to
     * another game.
     */
    private function refresh(MatchSession $session, SessionSnapshot $snapshot, Game $game, GameMode $mode, bool $reopened): void
    {
        if (in_array($session->state, [MatchSessionState::Waiting, MatchSessionState::Provisioning, MatchSessionState::Failed], true)) {
            if ($reopened || $session->game_id !== $game->id) {
                $session->forceFill(['engine' => $game->engine]);
            }

            $session->forceFill([
                'game_id' => $game->id,
                'game_mode_id' => $mode->id,
                'scheduled_at' => $snapshot->scheduledAt,
                'best_of' => $snapshot->bestOf,
                'map_pool' => $snapshot->mapPool,
            ]);
        }

        $session->forceFill(['sides' => $snapshot->sides]);
    }

    /**
     * The match was announced again without a game GameOps can run: an open
     * session of an earlier announcement gives up (C1, #784).
     */
    private function retract(SessionSnapshot $snapshot, string $reason): void
    {
        app(RetractMatchSession::class)->handle($snapshot->brandId, $snapshot->competitionMatchId, $reason);
    }

    private function insertIfMissing(SessionSnapshot $snapshot, Game $game, GameMode $mode): void
    {
        $now = now();

        MatchSession::withoutBrandScope()->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'brand_id' => $snapshot->brandId,
            'competition_match_id' => $snapshot->competitionMatchId,
            'competition_id' => $snapshot->competitionId,
            'event_id' => $snapshot->eventId,
            'game_id' => $game->id,
            'game_mode_id' => $mode->id,
            'engine' => $game->engine->value,
            'state' => MatchSessionState::Waiting->value,
            'scheduled_at' => $snapshot->scheduledAt,
            'best_of' => $snapshot->bestOf,
            'map_pool' => json_encode($snapshot->mapPool, JSON_THROW_ON_ERROR),
            'sides' => json_encode($snapshot->sides, JSON_THROW_ON_ERROR),
            'attempt' => 1,
            'allocation_failures' => 0,
            'allow_missing_accounts' => false,
            'handler_misses' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Failed at announce time (the pool or the sides, never a server): never
     * live and never given a server. A configure failure after a lease (even a reclaimed one) is the
     * desk's, and resurrecting it would reuse the attempt's idempotency key
     * (D-GOP-17).
     */
    private function failedAtAnnounce(MatchSession $session): bool
    {
        return $session->state === MatchSessionState::Failed
            && $session->failure_reason === FailureReason::ConfigureFailed
            && $session->live_at === null
            && Deployment::withoutBrandScope()->where('match_session_id', $session->id)->doesntExist();
    }
}
