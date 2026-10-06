<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Models\MatchSession;

/**
 * The one derivation of a lease's idempotency key and id (D-GOP-17,
 * Spawnpoint contract `LeaseId`). Spawnpoint derives the lease id from the
 * key, so GameOps can compute it before the 202 arrives: the webhook inbox
 * and the resync (slice 3) match leases with it.
 */
final class LeaseKeys
{
    public static function idempotencyKey(MatchSession $session, int $attempt): string
    {
        return self::idempotencyKeyFor((string) $session->id, $attempt);
    }

    /**
     * The same key from a bare session id: slice 3's webhook inbox and resync
     * hold only the id and the deployment's attempt.
     */
    public static function idempotencyKeyFor(string $sessionId, int $attempt): string
    {
        return 'konventix-'.$sessionId.'-'.$attempt;
    }

    public static function leaseIdFor(string $key): string
    {
        return 'lease-'.substr(hash('sha256', $key), 0, 16);
    }
}
