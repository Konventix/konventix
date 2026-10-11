<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: per-event admission numbers (ADR-0029), consumed by the
 * `admission/EventStatsCard` component the Event admin dashboard renders
 * through its `event.admin.dashboard` UI slot. Event never queries this
 * module's models directly — it only knows the slot's component name and the
 * event ULID; this endpoint is how the card gets its own data.
 *
 * `Admission` is brand-owned (ADR-0010); the admin host hardens `BrandScope`
 * to nothing (ADR-0029), so this uses the explicit `withoutBrandScope()`
 * escape hatch deliberately. That escape is also why the event is held to
 * the admin host's own operator first (`ScopesToOperator`): nothing else
 * stops a console account of another operator that knows the event ULID from
 * reading its numbers, so such a request reads 404 (#329 final review I2), as
 * does an event this module has no summary of. The counts then read by the
 * summary's brand as well as the event.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AdmissionStatsController
{
    use ScopesToOperator;

    public function __invoke(string $event): JsonResponse
    {
        Gate::authorize(Permission::ViewAdmissions->value);

        $summary = $this->findEventSummary($event);

        $admissions = Admission::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->get(['state']);

        $counts = collect(AdmissionState::cases())
            ->mapWithKeys(fn (AdmissionState $state): array => [
                $state->value => $admissions->where('state', $state)->count(),
            ]);

        // "Checked in of issued" (#92 D3): the guests' tickets only — a crew
        // admission carries an `assignment_id` (D-STF-01) and a revoked one
        // is no longer an access right. Checked in = a standing accepted `in`
        // scan on the current event day (the door's own day, see
        // `LatestAcceptedCheckIn`), however often the guest went out again.
        $guestIds = Admission::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->whereNull('assignment_id')
            ->where('state', '<>', AdmissionState::Revoked->value)
            ->select('id');

        $dayId = LatestAcceptedCheckIn::dayFor($summary->brand_id, $summary->event_id, now());

        $checkedIn = CheckIn::withoutBrandScope()
            ->standing()
            ->where('check_ins.brand_id', $summary->brand_id)
            ->where('check_ins.direction', 'in')
            ->when($dayId !== null, fn ($query) => $query->where('check_ins.event_day_id', $dayId))
            ->whereIn('check_ins.admission_id', $guestIds)
            ->distinct()
            ->count('check_ins.admission_id');

        return response()->json([
            'counts' => $counts,
            'total' => $admissions->count(),
            'checkedIn' => $checkedIn,
            'issuedGuests' => (clone $guestIds)->count(),
        ]);
    }
}
