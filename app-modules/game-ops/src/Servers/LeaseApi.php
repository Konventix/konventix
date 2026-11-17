<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Models\GameOpsConnection;

/**
 * The lease API a provider's driver speaks (spec §5.1, D-GOP-06). Shaped
 * after Spawnpoint's: asynchronous allocation, idempotent per request key,
 * release that is always safe to repeat. Every method takes the brand's
 * connection row, so a driver holds no per-brand state (Octane).
 *
 * Generic code does not call this: it asks `ServerProviders` for the
 * `ServerProvider` of a deployment (A5, #783), which is bound to its brand
 * and, for Spawnpoint, wraps the driver behind this interface.
 *
 * Errors are typed: `ProviderUnavailable` (retry), `ProviderMisconfigured`
 * (the connection is wrong, no retry), `ProviderRejected` (the request is
 * wrong, a bug, no retry). Messages carry the problem type and title only,
 * never a request or response body.
 */
interface LeaseApi
{
    /** Idempotent per request key; returns the lease in its current phase. */
    public function acquire(GameOpsConnection $connection, LeaseRequest $request): Lease;

    /**
     * Null when the provider itself says the lease no longer exists, treated
     * as released. A "not found" the provider did not answer itself (an
     * ingress, a proxy) throws `LeaseUnconfirmed` (C2).
     */
    public function status(GameOpsConnection $connection, string $leaseId): ?Lease;

    /** Only for a Ready lease. Never logged, persisted or put in a job payload. */
    public function credentials(GameOpsConnection $connection, string $leaseId): ServerCredentials;

    /** 202, 204 and 404 all mean done. */
    public function release(GameOpsConnection $connection, string $leaseId): void;

    /** @return list<Lease> every lease carrying the label, all phases */
    public function leasesLabelled(GameOpsConnection $connection, string $key, string $value): array;

    /** @return list<TemplateInfo> */
    public function templates(GameOpsConnection $connection): array;
}
