<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Contracts\Container\Container;
use Konventix\GameOps\Models\GameOpsConnection;

/**
 * Picks the provider driver for a brand's connection (spec §5.1). The driver
 * map comes from `GameOpsServiceProvider::registerBindings()`; the Spawnpoint
 * driver joins it in slice 3. `using()` is the test seam: a resolver that
 * answers one fake for every connection.
 */
final class ServerProviderResolver
{
    /**
     * @param  array<string, class-string<ServerProvider>>  $drivers  ConnectionKind value => driver
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $drivers = [],
        private readonly ?ServerProvider $override = null,
    ) {}

    public static function using(ServerProvider $provider): self
    {
        return new self(app(), [], $provider);
    }

    public function for(GameOpsConnection $connection): ServerProvider
    {
        if ($this->override !== null) {
            return $this->override;
        }

        $driver = $this->drivers[$connection->kind->value]
            ?? throw new ProviderMisconfigured("No server provider is installed for connections of kind {$connection->kind->value}.");

        /** @var ServerProvider */
        return $this->container->make($driver);
    }
}
