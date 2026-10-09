<?php

declare(strict_types=1);

namespace Konventix\Staffing\Audience;

use Konventix\Platform\Audience\EventAudienceContributor;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;

/**
 * Staffing's part of D-AUD-01: an accepted shift assignment — or a
 * completed one, so crew still see the event's gallery after the event.
 * The shift subquery escapes `BrandScope` itself: a nested relation query
 * re-applies the scope otherwise (`.ai/rules/app-modules-src.md`).
 */
final class StaffingEventAudience implements EventAudienceContributor
{
    private const array COUNTING = [AssignmentState::Accepted, AssignmentState::Completed];

    public function includes(string $userId, string $eventId): bool
    {
        return Assignment::withoutBrandScope()
            ->where('user_id', $userId)
            ->whereIn('state', self::COUNTING)
            ->whereIn('shift_id', Shift::withoutBrandScope()->where('event_id', $eventId)->select('id'))
            ->exists();
    }

    public function eventIdsFor(string $userId, string $brandId): array
    {
        return array_values(Shift::withoutBrandScope()
            ->forBrand($brandId)
            ->whereIn('id', Assignment::withoutBrandScope()
                ->where('user_id', $userId)
                ->whereIn('state', self::COUNTING)
                ->select('shift_id'))
            ->distinct()
            ->pluck('event_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function userIdsFor(string $eventId): array
    {
        return array_values(Assignment::withoutBrandScope()
            ->whereIn('state', self::COUNTING)
            ->whereIn('shift_id', Shift::withoutBrandScope()->where('event_id', $eventId)->select('id'))
            ->distinct()
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
