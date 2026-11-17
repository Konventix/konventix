<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;

/**
 * Where a deployment's server comes from, bound to its brand (A5, #783,
 * review §3): generic code asks `ServerProviders::for()` and never spells out
 * Spawnpoint or the catalogue. One implementation per `DeploymentProvider`:
 *
 * - `SpawnpointProvider`: a lease, taken asynchronously by `RequestLease`,
 *   read by status, given back by `ReleaseLease`.
 * - `CatalogueServerProvider`: a free server of the brand's catalogue,
 *   claimed in the same transaction that starts the provisioning cycle.
 * - `ManualServerProvider`: a server the desk attached; nothing to request.
 *
 * A server that is a lease (`holdsLeases()`) has a phase somebody must read
 * and a call that returns it. One that is not is a row GameOps holds, and
 * releasing it is ending that row: no lease phase, no webhook, no provider
 * call. Errors are the typed `Provider*` exceptions; messages never carry a
 * request or response body.
 */
interface ServerProvider
{
    public function kind(): DeploymentProvider;

    /** Whether the server is a lease at a provider (read by status, returned by a call). */
    public function holdsLeases(): bool;

    /**
     * Starts a provisioning cycle's server for a deployment in `requested`,
     * inside `AcquireServer`'s transaction with the session locked and in
     * `provisioning`. A lease provider queues its request after commit; a
     * provider with a pool takes a server there and then and sends the
     * session on to configuring, or refuses with `ServerPoolBusy` and the
     * whole transaction rolls back.
     */
    public function request(MatchSession $session, Deployment $deployment): void;

    /**
     * The provider call for a `requested` deployment (lease providers only,
     * from `RequestLease`, outside every transaction). Idempotent per request
     * key; returns the lease in its current phase.
     */
    public function acquire(MatchSession $session, Deployment $deployment): Lease;

    /**
     * The lease as it is now (lease providers only). Null when the provider
     * itself says it no longer exists; a "not found" it did not answer itself
     * throws `LeaseUnconfirmed` (C2).
     */
    public function status(Deployment $deployment): ?Lease;

    /**
     * The address and secrets a ready server is configured with, read only
     * now and kept in memory (never logged, persisted or put in a job
     * payload).
     *
     * @return array{0: ServerEndpoint, 1: ServerCredentials}
     */
    public function server(Deployment $deployment): array;

    /**
     * Gives the server back at the provider (lease providers only); always
     * safe to repeat. A provider that holds no lease has nothing to call.
     */
    public function release(Deployment $deployment): void;
}
