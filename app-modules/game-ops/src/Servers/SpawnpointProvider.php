<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\BrandConnections;
use Konventix\GameOps\Sessions\LeaseRequests;

/**
 * A brand's Spawnpoint (D-GOP-05, D-GOP-06) behind `ServerProvider`: the
 * brand's connection is read on every call (a provider holds no connection
 * state, Octane) and the lease driver of `ServerProviderResolver` does the
 * talking. A brand without a connection is a `ProviderMisconfigured` at the
 * first call, with the same words the jobs always used.
 *
 * Besides the interface it renews: a lease's total TTL grows, capped at its
 * template's maximum (spec §6.6), which only a lease has.
 */
final class SpawnpointProvider implements ServerProvider
{
    public function __construct(
        private readonly string $brandId,
        private readonly ServerProviderResolver $drivers,
    ) {}

    public function kind(): DeploymentProvider
    {
        return DeploymentProvider::Spawnpoint;
    }

    public function holdsLeases(): bool
    {
        return true;
    }

    public function request(MatchSession $session, Deployment $deployment): void
    {
        RequestLease::dispatch($deployment->id)->afterCommit();
    }

    public function acquire(MatchSession $session, Deployment $deployment): Lease
    {
        $connection = $this->connection();

        return $this->drivers->for($connection)->acquire($connection, LeaseRequests::for($session, $deployment));
    }

    public function status(Deployment $deployment): ?Lease
    {
        $connection = $this->connection();

        return $this->drivers->for($connection)->status($connection, (string) $deployment->lease_id);
    }

    public function server(Deployment $deployment): array
    {
        $connection = $this->connection();
        $driver = $this->drivers->for($connection);
        $leaseId = (string) $deployment->lease_id;

        $endpoint = $deployment->host !== null && $deployment->port !== null
            ? new ServerEndpoint($deployment->host, $deployment->port, $deployment->tv_port)
            : ($driver->status($connection, $leaseId)->endpoint ?? throw new ProviderRejected('The ready lease has no endpoint.'));

        return [$endpoint, $driver->credentials($connection, $leaseId)];
    }

    public function release(Deployment $deployment): void
    {
        $connection = $this->connection();

        $this->drivers->for($connection)->release($connection, (string) $deployment->lease_id);
    }

    /**
     * Whether this brand's driver can grow a lease at all.
     */
    public function canRenew(): bool
    {
        $connection = BrandConnections::spawnpoint($this->brandId);

        return $connection !== null && $this->drivers->for($connection) instanceof RenewsLeases;
    }

    /**
     * A new total TTL counted from allocation, never an increment.
     */
    public function renew(Deployment $deployment, int $totalTtlSeconds): Lease
    {
        $connection = $this->connection();
        $driver = $this->drivers->for($connection);

        if (! $driver instanceof RenewsLeases) {
            throw new ProviderMisconfigured('This brand\'s lease driver cannot renew a lease.');
        }

        return $driver->renew($connection, (string) $deployment->lease_id, $totalTtlSeconds);
    }

    /**
     * The longest total TTL the template allows (spec §6.6: Spawnpoint
     * answers 422 `ttl-exceeds-max` instead of capping). Unknown template or
     * no answer: no cap, and Spawnpoint's own answer decides.
     */
    public function templateMaximum(string $template): ?int
    {
        try {
            $connection = $this->connection();

            foreach ($this->drivers->for($connection)->templates($connection) as $info) {
                if ($info->name === $template && $info->maxTtlSeconds > 0) {
                    return $info->maxTtlSeconds;
                }
            }
        } catch (ProviderUnavailable|ProviderMisconfigured|ProviderRejected) {
            return null;
        }

        return null;
    }

    private function connection(): GameOpsConnection
    {
        return BrandConnections::spawnpoint($this->brandId)
            ?? throw new ProviderMisconfigured('No Spawnpoint connection is configured for this brand.');
    }
}
