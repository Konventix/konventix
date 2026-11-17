<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\Deployment;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A lease read answered 404, but not in Spawnpoint's own words
 * (`LeaseUnconfirmed`, C2, RUN-02): an ingress being recreated or a proxy
 * may answer that while Spawnpoint still holds the lease and a match runs on
 * it. One observation changes nothing. Two reconcile ticks in a row, and
 * the lease counts as gone: `ApplyLeasePhase` with null, exactly as
 * Spawnpoint's own "lease not found" would. Any lease answer in between
 * resets the count (`ApplyLeasePhase`), like `RecordHandlerMiss` for TMT2.
 *
 * Only the one-minute reconcile dispatches it, once per deployment and run,
 * so two observations are always two ticks: the resync and the webhook job
 * leave an unconfirmed 404 to it.
 */
final class RecordLeaseMiss implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    /** Unconfirmed 404s in a row that count as gone. */
    public const int GONE_AFTER = 2;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment): void
    {
        DB::transaction(function () use ($deployment): void {
            [, $deployment] = $this->lockDeployment($deployment);

            if ($deployment->provider === DeploymentProvider::Manual || $deployment->state->isTerminal()) {
                return;
            }

            $deployment->forceFill(['lease_misses' => $deployment->lease_misses + 1])->save();

            if ($deployment->lease_misses >= self::GONE_AFTER) {
                app(ApplyLeasePhase::class)->handle($deployment, null);
            }
        });
    }
}
