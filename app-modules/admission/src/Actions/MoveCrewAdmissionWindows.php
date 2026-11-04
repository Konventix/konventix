<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\CrewValidityWindow;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A shift moved in time: every live crew badge of that shift follows (#134).
 *
 * Revoked and expired badges are left alone: moving a shift never brings back
 * access that was taken. Idempotent: the same event twice writes the same
 * window. Returns the number of badges moved.
 *
 * Takes scalars, never Staffing's classes (ADR-0004). ADR-0015 step 2: system
 * actor only (`SystemOnly`).
 */
final class MoveCrewAdmissionWindows implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $shiftId, string $brandId, string $startsAt, string $endsAt): int
    {
        $window = CrewValidityWindow::around($startsAt, $endsAt);

        return DB::transaction(fn (): int => Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('shift_id', $shiftId)
            ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
            ->update($window));
    }
}
