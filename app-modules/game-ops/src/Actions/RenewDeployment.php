<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Servers\Lease;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A renewed lease (spec §6.6). The new expiry is the allocation plus the new
 * total TTL. Spawnpoint's answer may still show the old `expiresAt` for a
 * moment (guide §5), so it is computed rather than copied, and never moves
 * backwards.
 */
final class RenewDeployment implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, Lease $renewed): void
    {
        DB::transaction(function () use ($deployment, $renewed): void {
            [, $deployment] = $this->lockDeployment($deployment);

            $allocatedAt = $renewed->allocatedAt ?? $deployment->allocated_at;

            if ($allocatedAt === null || ! in_array($deployment->state, [DeploymentState::Ready, DeploymentState::InUse], true)) {
                return;
            }

            $expiresAt = $allocatedAt->addSeconds($renewed->ttlSeconds);

            if ($deployment->expires_at === null || $expiresAt->greaterThan($deployment->expires_at)) {
                $deployment->forceFill(['expires_at' => $expiresAt])->save();
            }
        });
    }
}
