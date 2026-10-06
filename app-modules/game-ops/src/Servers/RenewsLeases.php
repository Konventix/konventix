<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Models\GameOpsConnection;

/**
 * The optional second capability of a provider (spec §5.1): grow a lease's
 * lifetime. `$totalTtlSeconds` is the new total counted from allocation,
 * never an increment, and can only grow.
 */
interface RenewsLeases
{
    public function renew(GameOpsConnection $connection, string $leaseId, int $totalTtlSeconds): Lease;
}
