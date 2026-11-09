<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\ServerSample;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Forgets server status samples older than
 * `game-ops.status.history_retention_days` (30, D-GOP-24). Run by
 * `game-ops:resync`, beside the webhook receipts.
 */
final class PruneServerSamples implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subDays(max(1, (int) config('game-ops.status.history_retention_days', 30)));

        return ServerSample::query()->where('minute', '<', $cutoff)->delete();
    }
}
