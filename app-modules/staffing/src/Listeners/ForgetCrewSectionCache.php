<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Illuminate\Support\Facades\Cache;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\ShiftCancelled;
use Konventix\Staffing\Events\ShiftChanged;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Public\CrewSection;

/**
 * Drops the public crew section's cached member lists (`CrewSection`)
 * whenever a change could alter them, so the minute-long cache only ever
 * softens load and never hides an edit.
 *
 * Roster events name their event and brand, so one key goes. A profile
 * change (handle, display name, the listing opt-in) or an avatar change
 * names only the person, so every event they are on the crew of goes —
 * looked up from their accepted assignments rather than by cache tag,
 * because the store need not support tags.
 */
final class ForgetCrewSectionCache
{
    public function handleRoster(AssignmentAccepted|AssignmentReleased|ShiftPublished|ShiftCancelled|ShiftChanged $event): void
    {
        Cache::forget(CrewSection::cacheKey($event->brandId, $event->eventId));
    }

    public function handleProfileUpdated(UserProfileUpdated $event): void
    {
        self::forgetCrewOf($event->userId);
    }

    public function handleMembershipUpdated(BrandMembershipProfileUpdated $event): void
    {
        self::forgetCrewOf($event->userId, $event->brandId);
    }

    /**
     * Forgets the crew section of every event the person holds an accepted
     * assignment on (in one brand, or in all of them). Public for the GDPR
     * handler, whose erasure changes the person without any profile event.
     */
    public static function forgetCrewOf(string $userId, ?string $brandId = null): void
    {
        foreach (self::crewKeysOf($userId, $brandId) as $key) {
            Cache::forget($key);
        }
    }

    /**
     * The cache keys {@see forgetCrewOf()} would drop: one per event the
     * person holds an accepted assignment on. Public so the account merge
     * can read them before the rows move and forget them after the commit.
     *
     * @return list<string>
     */
    public static function crewKeysOf(string $userId, ?string $brandId = null): array
    {
        $rows = Assignment::withoutBrandScope()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->where('assignments.user_id', $userId)
            ->where('assignments.state', AssignmentState::Accepted->value)
            ->when($brandId !== null, fn ($query) => $query->where('assignments.brand_id', $brandId))
            ->distinct()
            ->get(['assignments.brand_id', 'shifts.event_id']);

        return array_values($rows
            ->map(static fn (Assignment $row): string => CrewSection::cacheKey((string) $row->brand_id, (string) $row->getAttribute('event_id')))
            ->all());
    }
}
