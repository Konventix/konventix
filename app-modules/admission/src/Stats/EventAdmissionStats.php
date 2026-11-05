<?php

declare(strict_types=1);

namespace Konventix\Admission\Stats;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;

/**
 * The admission figures of one event, computed from the builder
 * `Queries\EventAdmissionStatsQuery` returned for the caller's actor — the
 * Query decides which rows may be counted, this only counts (addendum R12,
 * §4). The event dashboard's stats endpoint and the console dashboard's
 * checked-in card read the same numbers through here, so they cannot drift.
 *
 * `check_ins` is brand-owned and the admin host reads no `BrandScope`, so the
 * brand is an explicit condition.
 */
final class EventAdmissionStats
{
    /**
     * Admissions per lifecycle state, every state present (zero when none),
     * in the enum's case order.
     *
     * @param  Builder<Admission>  $admissions
     * @return array<string, int>
     */
    public function stateCounts(Builder $admissions): array
    {
        $found = (clone $admissions)
            ->reorder()
            ->toBase()
            ->selectRaw('state, count(*) as n')
            ->groupBy('state')
            ->pluck('n', 'state');

        $counts = [];

        foreach (AdmissionState::cases() as $state) {
            $counts[$state->value] = (int) ($found[$state->value] ?? 0);
        }

        return $counts;
    }

    /**
     * "Checked in of issued" (#92 D3): the guests' tickets only — a crew
     * admission has no registration (D-STF-01, #661) and a revoked one is no
     * longer an access right. Checked in = a standing accepted `in` scan on
     * `$dayId` (the door's own day, see `LatestAcceptedCheckIn`), or on any
     * day when it is null, however often the guest went out again.
     *
     * @param  Builder<Admission>  $admissions
     */
    public function guestCheckIns(Builder $admissions, string $brandId, ?string $dayId): GuestCheckIns
    {
        $guestIds = (clone $admissions)
            ->whereNotNull('registration_id')
            ->where('state', '<>', AdmissionState::Revoked->value)
            ->select('id');

        $checkedIn = CheckIn::withoutBrandScope()
            ->standing()
            ->where('check_ins.brand_id', $brandId)
            ->where('check_ins.direction', 'in')
            ->when($dayId !== null, fn ($query) => $query->where('check_ins.event_day_id', $dayId))
            ->whereIn('check_ins.admission_id', $guestIds)
            ->distinct()
            ->count('check_ins.admission_id');

        return new GuestCheckIns(
            checkedIn: $checkedIn,
            issuedGuests: (clone $guestIds)->count(),
        );
    }
}
