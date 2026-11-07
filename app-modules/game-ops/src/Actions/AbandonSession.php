<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Events\MatchSessionClosed;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The desk gives up on a session (spec §11): the same as `CancelSession`,
 * under its own name so the audit trail says who did it and why. The
 * console asks for confirmation on a live session (the reclaim rule's desk
 * confirmation, spec §4.5).
 */
final class AbandonSession implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session): void
    {
        app(CancelSession::class)->handle($session, MatchSessionClosed::ABANDONED);
        AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-abandoned', (string) $session->getKey(), (string) $session->brand_id));
    }
}
