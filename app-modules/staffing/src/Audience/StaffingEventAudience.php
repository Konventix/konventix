<?php

declare(strict_types=1);

namespace Konventix\Staffing\Audience;

use Konventix\Platform\Audience\EventAudienceContributor;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\Shift;

/**
 * Staffing's part of D-AUD-01: a person on the event's crew list (#661) — or
 * holding an accepted shift assignment, or a completed one, so crew still see
 * the event's gallery after the event. The list already follows the
 * assignments, so the second half only matters for what the list does not yet
 * hold (before the crew list was backfilled, and a completed shift of a person
 * who was taken off the list since). The shift subquery escapes `BrandScope`
 * itself: a nested relation query re-applies the scope otherwise
 * (`.ai/rules/app-modules-src.md`).
 */
final class StaffingEventAudience implements EventAudienceContributor
{
    private const array COUNTING = [AssignmentState::Accepted, AssignmentState::Completed];

    public function includes(string $userId, string $eventId): bool
    {
        return CrewMember::withoutBrandScope()->where('user_id', $userId)->where('event_id', $eventId)->exists()
            || Assignment::withoutBrandScope()
                ->where('user_id', $userId)
                ->whereIn('state', self::COUNTING)
                ->whereIn('shift_id', Shift::withoutBrandScope()->where('event_id', $eventId)->select('id'))
                ->exists();
    }

    public function eventIdsFor(string $userId, string $brandId): array
    {
        $viaShifts = Shift::withoutBrandScope()
            ->forBrand($brandId)
            ->whereIn('id', Assignment::withoutBrandScope()
                ->where('user_id', $userId)
                ->whereIn('state', self::COUNTING)
                ->select('shift_id'))
            ->distinct()
            ->pluck('event_id');

        $viaList = CrewMember::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('user_id', $userId)
            ->pluck('event_id');

        return array_values($viaShifts->merge($viaList)->unique()->map(static fn (mixed $id): string => (string) $id)->all());
    }

    public function userIdsFor(string $eventId): array
    {
        $viaShifts = Assignment::withoutBrandScope()
            ->whereIn('state', self::COUNTING)
            ->whereIn('shift_id', Shift::withoutBrandScope()->where('event_id', $eventId)->select('id'))
            ->distinct()
            ->pluck('user_id');

        $viaList = CrewMember::withoutBrandScope()->where('event_id', $eventId)->pluck('user_id');

        return array_values($viaShifts->merge($viaList)->unique()->map(static fn (mixed $id): string => (string) $id)->all());
    }
}
