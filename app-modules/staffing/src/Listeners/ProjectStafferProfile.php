<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Staffing\Models\StafferProfile;

/**
 * Keeps `staffer_profiles` in step with Identity's account events (design
 * §3.1, ADR-0004). Registration carries no attendee-list choice, so only a
 * profile update touches `listed`; a new row starts unlisted.
 *
 * Not gated on the module (Agenda's precedent): a brand that switches
 * Staffing on later must find its people already here.
 */
final class ProjectStafferProfile
{
    public function handle(UserRegistered|UserProfileUpdated $event): void
    {
        $attributes = ['display_name' => $event->displayName, 'username' => $event->username, 'email' => $event->email];

        if ($event instanceof UserProfileUpdated) {
            $attributes['listed'] = $event->listedInAttendees;
        }

        StafferProfile::query()->updateOrCreate(['id' => $event->userId], $attributes);
    }
}
