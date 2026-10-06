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
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * TMT2 answered that it does not know the session's match (spec §6.6). Two
 * ticks in a row, and the session goes to the desk with `handler_lost`
 * (TMT2 restarted and lost its matches); the server is kept so the desk can
 * retry on it. Any handler sign in between resets the count
 * (`MarkHandlerSeen`).
 *
 * Not in the plan's contract list: the miss count needs an owner that the
 * reconcile command dispatches.
 */
final class RecordHandlerMiss implements AuthorizesRows, AuthorizingAction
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

            if ($session->state !== MatchSessionState::Live) {
                return;
            }

            $session->forceFill(['handler_misses' => $session->handler_misses + 1])->save();

            if ($session->handler_misses >= 2) {
                app(FailSession::class)->handle($session, FailureReason::HandlerLost, 'TMT2 no longer knows the match.');
            }
        });
    }
}
