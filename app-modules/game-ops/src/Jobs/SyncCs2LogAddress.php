<?php

declare(strict_types=1);

namespace Konventix\GameOps\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\GameOps\Actions\AssertCs2LogAddress;
use Konventix\GameOps\Actions\RemoveCs2LogAddress;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use RuntimeException;
use Throwable;

/**
 * Brings one fun server's HTTP log address in line with the catalogue
 * (D-GOP-27, #760): first removes `$removeUrl` (the address a switch-off or a
 * rotation left behind; encrypted, because it holds the old secret), then, if
 * the server is a switched-on fun server, makes sure the current address is
 * registered. Run from the switch, from a rotation and, for every fun server,
 * every few minutes by `game-ops:assert-cs2-log-addresses`. One at a time per
 * server (unique until processing). Never fails the queue: an unreachable
 * server is tried again at the next round; anything thrown is reported by
 * class only, because an exception can quote the RCON command, which holds the
 * secret.
 */
final class SyncCs2LogAddress implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $serverId,
        public readonly ?string $removeUrl = null,
    ) {
        $this->onQueue('game-ops');
    }

    public function uniqueId(): string
    {
        return $this->serverId.':'.($this->removeUrl === null ? 'assert' : md5($this->removeUrl));
    }

    public function handle(ActionDispatcher $dispatcher): void
    {
        try {
            $server = StaticServer::withoutBrandScope()->find($this->serverId);

            if ($server === null
                || $server->kind !== ServerKind::Cs2
                || ! app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $server->brand_id)) {
                return;
            }

            $system = $dispatcher->as(Actor::system('game-ops:cs2-log'));

            if ($this->removeUrl !== null) {
                $system->dispatch(RemoveCs2LogAddress::class, $server, $this->removeUrl);
            }

            if ($server->is_fun_server) {
                $system->dispatch(AssertCs2LogAddress::class, $server);
            }
        } catch (Throwable $exception) {
            report(new RuntimeException('CS2 log address sync failed: '.$exception::class));
        }
    }
}
