<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Servers\Lease;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Spawnpoint accepted the request (spec §6.2 step 3): the lease id is kept
 * and the deployment is `allocating`. If the deployment was released while
 * the request was in flight (the desk abandoned, a manual server replaced
 * it), the lease that just appeared goes straight back.
 */
final class RecordLeaseRequested implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, Lease $lease): void
    {
        DB::transaction(function () use ($deployment, $lease): void {
            [, $deployment] = $this->lockDeployment($deployment);

            $deployment->lease_id ??= $lease->id;

            if ($deployment->state === DeploymentState::Requested) {
                $deployment->state = DeploymentState::Allocating;
                $deployment->save();

                return;
            }

            $deployment->save();

            $gone = $deployment->state->isTerminal() || $deployment->state === DeploymentState::Releasing;

            if ($gone && ! $lease->phase->isTerminal()) {
                ReleaseLease::dispatch($deployment->id)->afterCommit();
            }
        });
    }
}
