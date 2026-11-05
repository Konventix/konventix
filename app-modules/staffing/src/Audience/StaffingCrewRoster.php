<?php

declare(strict_types=1);

namespace Konventix\Staffing\Audience;

use Konventix\Platform\Audience\CrewRoster;
use Konventix\Staffing\Models\CrewMember;

/**
 * Staffing's answer to Platform's `CrewRoster`: the person has a row in
 * `crew_members` for the event. The row is the one place that decides it
 * (`CrewMembership`, D-CRW-02), so this reads nothing else.
 */
final class StaffingCrewRoster implements CrewRoster
{
    public function isCrew(string $brandId, string $eventId, string $userId): bool
    {
        return CrewMember::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('user_id', $userId)
            ->exists();
    }
}
