<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The scheduled cleanup of label jobs (#655): `pending` and `fetched` jobs
 * older than thirty minutes become `expired`, and jobs older than thirty days
 * are deleted. A label is never stored, so there is nothing else to remove.
 */
final class ExpireAndPruneLabelJobs implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @return array{expired: int, pruned: int}
     */
    public function handle(): array
    {
        $expired = LabelJob::withoutBrandScope()
            ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched])
            ->where('created_at', '<=', now()->subMinutes(LabelJob::EXPIRES_AFTER_MINUTES))
            ->update(['status' => LabelJobStatus::Expired, 'expired_at' => now()]);

        $pruned = LabelJob::withoutBrandScope()
            ->where('created_at', '<=', now()->subDays(LabelJob::PRUNE_AFTER_DAYS))
            ->delete();

        return ['expired' => $expired, 'pruned' => $pruned];
    }
}
