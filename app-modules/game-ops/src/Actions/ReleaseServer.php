<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\IllegalSessionTransition;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk's "Release server" (spec §11, final review M2): gives the
 * session's current server back and never strands the session. A session
 * that is still provisioning, configuring or live has just lost its server,
 * so it fails `server_lost` after the release — retry and manual server are
 * then on offer — and a live session's TMT2 match is stopped after commit,
 * so TMT2 does not keep a match on a server that is gone. A failed or
 * terminal session only gives the server back. Audited as
 * `game-ops.session-server-released` (#751).
 */
final class ReleaseServer implements AuthorizesRows, AuthorizingAction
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
            $current = $session->currentDeployment();

            if ($current === null || ! $current->state->holdsServer()) {
                // Another desk member or a webhook got there first.
                throw IllegalSessionTransition::between($session->state, $session->state);
            }

            app(ReleaseDeployment::class)->handle($current);
            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-server-released', (string) $session->getKey(), (string) $session->brand_id, ['deployment_id' => (string) $current->getKey()]));

            if ($session->state->isTerminal() || $session->state === MatchSessionState::Failed) {
                return;
            }

            $wasLive = $session->state === MatchSessionState::Live;
            $handlerMatchId = $session->handler_match_id;

            app(FailSession::class)->handle($session, FailureReason::ServerLost, __('Released by the desk.'));

            if ($wasLive && $handlerMatchId !== null) {
                AbortHandlerMatch::dispatch($session->id, $handlerMatchId)->afterCommit();
            }
        });
    }
}
