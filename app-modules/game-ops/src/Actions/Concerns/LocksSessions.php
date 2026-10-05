<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions\Concerns;

use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;

/**
 * Row locks in one order, always: the session, then the deployment. Two
 * jobs for one session (a webhook and a reconcile tick) then queue behind
 * each other instead of deadlocking, and every Action re-reads the state it
 * acts on. Call inside `DB::transaction()`.
 */
trait LocksSessions
{
    private function lockSession(MatchSession $session): MatchSession
    {
        /** @var MatchSession */
        return MatchSession::withoutBrandScope()->lockForUpdate()->findOrFail($session->id);
    }

    /**
     * @return array{0: MatchSession, 1: Deployment}
     */
    private function lockDeployment(Deployment $deployment): array
    {
        /** @var MatchSession $session */
        $session = MatchSession::withoutBrandScope()->lockForUpdate()->findOrFail($deployment->match_session_id);

        /** @var Deployment $locked */
        $locked = Deployment::withoutBrandScope()->lockForUpdate()->findOrFail($deployment->id);

        return [$session, $locked];
    }
}
