<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The server is gone (spec §9.4): nobody should be told to connect to it
 * any more. Address and password are cleared; the session state stays, so
 * the desk still sees how the session ended. Only the server the row
 * points at is cleared (`deployment_id`).
 */
final class ClearMatchServer
{
    public function handle(DeploymentDestroyed $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        DB::transaction(function () use ($event): void {
            $server = MatchServer::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->where('match_id', $event->competitionMatchId)
                ->lockForUpdate()
                ->first();

            // A late teardown of an earlier server (a desk retry, a manual
            // server whose release finished late) must not wipe the address
            // of the one that is live now. No time guard on top: the same
            // deployment is the same server whatever else was heard since.
            if (! $server instanceof MatchServer
                || ($server->deployment_id !== null && $server->deployment_id !== $event->deploymentId)) {
                return;
            }

            $server->forceFill([
                'connect_host' => null,
                'connect_port' => null,
                'tv_port' => null,
                'server_password' => null,
            ])->save();
        });
    }
}
