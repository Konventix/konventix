<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Competition says the match has a result (`MatchFinished`, spec §6.5): the
 * desk recorded it before TMT2 did, or TMT2's own report already ended the
 * session (then nothing happens here). A live session ends `ended`; one that
 * never went live ends `cancelled` (slice deviation 6). The server goes back
 * and a TMT2 match still running is stopped.
 */
final class EndSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = $this->lockSession($session);

            if ($session->state->isTerminal()) {
                return;
            }

            if ($session->state !== MatchSessionState::Live) {
                // Never live: nothing was played here. Same exits as a
                // retraction: cancelled, server returned, TMT2 match stopped.
                app(CancelSession::class)->handle($session);

                return;
            }

            SessionTransitions::move($session, MatchSessionState::Ended);
            $session->forceFill(['ended_at' => CarbonImmutable::now(), 'unhealthy_since' => null])->save();

            $current = $session->currentDeployment();

            if ($current !== null) {
                app(ReleaseDeployment::class)->handle($current);
            }

            if ($session->handler_match_id !== null) {
                AbortHandlerMatch::dispatch($session->id, $session->handler_match_id)->afterCommit();
            }
        });
    }
}
