<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Models\Deployment;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A server is gone: the deployment ends `released`, `expired` or (a lost
 * server) `failed`, a manual server's secrets are wiped, and
 * `DeploymentDestroyed` goes out exactly once (a second call finds a
 * terminal row and does nothing).
 */
final class RecordDeploymentReleased implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, DeploymentState $final): void
    {
        if (! in_array($final, [DeploymentState::Released, DeploymentState::Expired, DeploymentState::Failed], true)) {
            throw new InvalidArgumentException('A server that was given out ends released, expired or failed.');
        }

        DB::transaction(function () use ($deployment, $final): void {
            [$session, $deployment] = $this->lockDeployment($deployment);

            if ($deployment->state->isTerminal()) {
                return;
            }

            $at = CarbonImmutable::now();
            $deployment->forceFill(['state' => $final, 'released_at' => $at, 'manual_secrets' => null])->save();

            AfterCommit::dispatch(new DeploymentDestroyed(
                deploymentId: $deployment->id,
                competitionMatchId: $session->competition_match_id,
                brandId: $deployment->brand_id,
                destroyedAt: $at->toIso8601String(),
            ));
        });
    }
}
