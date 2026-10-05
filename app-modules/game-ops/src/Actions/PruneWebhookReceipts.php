<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\WebhookReceipt;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Forgets webhook receipts older than `game-ops.receipt_retention_days`
 * (7, spec §4.6). Spawnpoint gives an event up after an hour, so a week
 * of ids is far more dedupe than any replay needs. Run by `game-ops:resync`.
 */
final class PruneWebhookReceipts implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subDays((int) config('game-ops.receipt_retention_days', 7));

        return WebhookReceipt::query()->where('received_at', '<', $cutoff)->delete();
    }
}
