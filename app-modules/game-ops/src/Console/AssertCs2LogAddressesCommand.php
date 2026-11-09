<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Illuminate\Console\Command;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\SyncCs2LogAddress;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Re-asserts the HTTP log address on every switched-on fun CS2 server
 * (D-GOP-27, #760), every five minutes: a server restart drops it, and
 * nothing else tells Konventix. One job per server, so a slow or dead server
 * costs its own timeout, not the round's. The module gate is asked per brand:
 * the scheduler has no brand.
 */
final class AssertCs2LogAddressesCommand extends Command
{
    protected $signature = 'game-ops:assert-cs2-log-addresses';

    protected $description = 'Make sure every fun CS2 server posts its log to Konventix.';

    public function handle(ModuleGate $gate): int
    {
        $count = 0;

        StaticServer::withoutBrandScope()
            ->where('kind', ServerKind::Cs2->value)
            ->where('is_fun_server', true)
            ->where('is_enabled', true)
            ->orderBy('id')
            ->each(function (StaticServer $server) use ($gate, &$count): void {
                if ($gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $server->brand_id)) {
                    SyncCs2LogAddress::dispatch((string) $server->getKey());
                    $count++;
                }
            });

        $this->info("Queued {$count} CS2 log address checks.");

        return self::SUCCESS;
    }
}
