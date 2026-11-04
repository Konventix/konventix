<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Models\Person;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;

/**
 * Projects Identity's account events into the person read model (upsert —
 * idempotent and replayable), mirroring Registration's `ProjectRegistrant`
 * and Messaging's `ProjectRecipient`. Registered in
 * `AdmissionServiceProvider::registerListeners()` for both events, and
 * backfilled by the existing `identity:replay-profiles` (it re-emits
 * `UserProfileUpdated`, which this listener already handles).
 *
 * The `Konventix\Identity\Events\` imports are the sanctioned exception
 * (ADR-0004). The handle is kept beside the display name (ADR-0065): the
 * pages print `@username`, the PDF and the console the name.
 */
final class ProjectPerson
{
    public function handle(UserRegistered|UserProfileUpdated $event): void
    {
        // An erased person stays erased: a replayed or late profile event must
        // not bring the name back after `AdmissionGdprHandler` scrubbed it.
        if (Person::query()->find($event->userId)?->isErased()) {
            return;
        }

        $attributes = ['display_name' => $event->displayName, 'username' => $event->username, 'email' => $event->email];

        // Only the profile event carries the handles (#655): a registration
        // leaves a row's existing ones alone.
        if ($event instanceof UserProfileUpdated) {
            $attributes['social_links'] = $event->socialLinks;
        }

        Person::query()->updateOrCreate(['id' => $event->userId], $attributes);
    }
}
