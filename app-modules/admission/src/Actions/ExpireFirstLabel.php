<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Expires an admission's still-pending `first` label job (#655): its check-in
 * was cancelled, so nobody is waiting for the label. A job the station has
 * already fetched is left alone (it may be printing). Returns the number of
 * jobs expired.
 */
final class ExpireFirstLabel implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $brandId, string $admissionId): int
    {
        return LabelJob::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->where('kind', LabelJobKind::First)
            ->where('status', LabelJobStatus::Pending)
            ->update(['status' => LabelJobStatus::Expired, 'expired_at' => now()]);
    }
}
