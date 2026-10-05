<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;

/**
 * A brand's connection of one kind, read without the brand scope: jobs,
 * listeners and the scheduler have no brand in context, and the admin host
 * hardens the scope to zero rows (ADR-0029).
 */
final class BrandConnections
{
    public static function spawnpoint(string $brandId): ?GameOpsConnection
    {
        return self::of($brandId, ConnectionKind::Spawnpoint);
    }

    public static function tmt2(string $brandId): ?GameOpsConnection
    {
        return self::of($brandId, ConnectionKind::Tmt2);
    }

    private static function of(string $brandId, ConnectionKind $kind): ?GameOpsConnection
    {
        /** @var GameOpsConnection|null */
        return GameOpsConnection::withoutBrandScope()->forBrand($brandId)->where('kind', $kind)->first();
    }
}
