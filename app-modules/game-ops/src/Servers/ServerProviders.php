<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Illuminate\Contracts\Container\Container;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Models\Deployment;

/**
 * The server provider of a deployment's provenance, bound to a brand (A5,
 * #783; replaces the resolver that suggested a choice and always answered
 * Spawnpoint). The map is an exhaustive `match`: a new `DeploymentProvider`
 * without a provider fails static analysis. Built per call and never kept, so
 * a provider holds no brand between jobs (Octane); the lease driver still
 * comes from `ServerProviderResolver`, which tests swap for a fake.
 */
final class ServerProviders
{
    public function __construct(private readonly Container $container) {}

    public function for(DeploymentProvider $provider, string $brandId): ServerProvider
    {
        return match ($provider) {
            DeploymentProvider::Spawnpoint => new SpawnpointProvider($brandId, $this->container->make(ServerProviderResolver::class)),
            DeploymentProvider::Catalogue => new CatalogueServerProvider,
            DeploymentProvider::Manual => new ManualServerProvider,
        };
    }

    public function forDeployment(Deployment $deployment): ServerProvider
    {
        return $this->for($deployment->provider, $deployment->brand_id);
    }
}
