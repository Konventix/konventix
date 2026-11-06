<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\SessionTransitions;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Starts a provisioning cycle (spec §6.2): the lead tick at
 * `scheduled_at − lead_minutes`, or the desk's "Start server now". A
 * session that already holds or awaits a server answers that deployment, so
 * the tick and a click in the same minute ask Spawnpoint once (Review Focus
 * 1). From `waiting` or `failed` only; the request itself goes out after
 * commit, from `RequestLease`, never inside this transaction.
 *
 * A request that asks for a server is audited (`game-ops.session-server-requested`,
 * #751): the tick's system actor, the desk, or a token. `$record` is false for
 * `RetrySession`, which audits the retry as a whole.
 *
 * Not in the plan: the attempt number moves past every attempt that already
 * has a deployment, so the idempotency key of a start from `failed` is new.
 */
final class AcquireServer implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(MatchSession $session, bool $record = true): Deployment
    {
        return DB::transaction(function () use ($session, $record): Deployment {
            $session = $this->lockSession($session);
            $current = $session->currentDeployment();

            if ($current !== null) {
                return $current;
            }

            SessionTransitions::move($session, MatchSessionState::Provisioning);

            // A key is never reused: Spawnpoint would replay the lease of the
            // attempt that already ended. A desk start from `failed` therefore
            // moves on to the next attempt number.
            $lastAttempt = (int) Deployment::withoutBrandScope()->where('match_session_id', $session->id)->max('attempt');

            $session->forceFill([
                'attempt' => max($session->attempt, $lastAttempt + 1),
                'allocation_failures' => 0,
                'failure_reason' => null,
                'failure_detail' => null,
                'failed_at' => null,
            ])->save();

            $deployment = new Deployment;
            $deployment->forceFill([
                'brand_id' => $session->brand_id,
                'match_session_id' => $session->id,
                'provider' => DeploymentProvider::Spawnpoint,
                'attempt' => $session->attempt,
                'state' => DeploymentState::Requested,
            ])->save();

            RequestLease::dispatch($deployment->id)->afterCommit();

            if ($record) {
                AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.session-server-requested', (string) $session->getKey(), (string) $session->brand_id, ['attempt' => (int) $session->attempt]));
            }

            return $deployment;
        });
    }
}
