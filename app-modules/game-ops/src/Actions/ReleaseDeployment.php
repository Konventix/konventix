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
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Gives a server back (spec §6). A server GameOps holds as a row (desk-attached
 * or claimed from the catalogue), or a lease that was never requested
 * successfully, ends at once; a Spawnpoint lease goes `releasing`
 * and `ReleaseLease` returns it after commit. Repeating is a no-op.
 */
final class ReleaseDeployment implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment): void
    {
        DB::transaction(function () use ($deployment): void {
            [, $deployment] = $this->lockDeployment($deployment);

            if ($deployment->state->isTerminal() || $deployment->state === DeploymentState::Releasing) {
                return;
            }

            if (! $deployment->provider->holdsLeases() || $deployment->lease_id === null) {
                app(RecordDeploymentReleased::class)->handle($deployment, DeploymentState::Released);

                return;
            }

            $deployment->forceFill(['state' => DeploymentState::Releasing])->save();
            ReleaseLease::dispatch($deployment->id)->afterCommit();
        });
    }
}
