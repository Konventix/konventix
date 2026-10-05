<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Konventix\Competition\Models\MatchServer;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The server is gone (spec §9.4): nobody should be told to connect to it
 * any more. Address and password are cleared; the session state stays, so
 * the desk still sees how the session ended.
 */
final class ClearMatchServer
{
    public function handle(DeploymentDestroyed $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        MatchServer::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('match_id', $event->competitionMatchId)
            ->update([
                'connect_host' => null,
                'connect_port' => null,
                'tv_port' => null,
                'server_password' => null,
                'updated_at' => now(),
            ]);
    }
}
