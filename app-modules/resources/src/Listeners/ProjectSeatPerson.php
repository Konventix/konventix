<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Resources\Models\SeatPerson;
use Konventix\Resources\Support\PublicSeatNames;

/**
 * Keeps Resources' copy of who may be named on a public seat plan (ADR-0089
 * §1): the handle and the opt-in, from the profile of record that travels on
 * `UserProfileUpdated` (ADR-0004; the `Konventix\Identity\Events\` import is
 * the sanctioned exception).
 *
 * A row exists for every account (#817): an event that lets its signed-in
 * attendees see every occupied place's handle needs the handles of people who
 * never opted in for the public plan, and `shows_seat_publicly` false is what
 * "has not agreed" reads as. A save that changes neither value writes nothing.
 * Upsert semantics make it idempotent and replayable
 * (`identity:replay-profiles`, which fills the rows of accounts from before).
 *
 * When what a plan would print changes — the person agrees, withdraws, gets a
 * row or a new handle — the cached answers of their events are dropped
 * (`PublicSeatNames::forgetEventsOf()`), so the new state is the next read,
 * not the next TTL. A save that changes nothing visible bumps nothing.
 *
 * **A tombstone is never revived**: an event already in flight when the
 * erasure landed, or a replay, must not give a name back
 * (`SeatPerson::isErased()`, the shape of Competition's #336 guard).
 *
 * Ungated on the module flag, like every read-model projector (ADR-0003): a
 * brand that switches Resources on mid-event must find the consents already
 * here. Registered explicitly in `ResourcesServiceProvider` (modular's event
 * discovery is off, `.ai/rules/listeners.md`).
 */
final class ProjectSeatPerson
{
    public function __construct(private readonly PublicSeatNames $names) {}

    public function handle(UserProfileUpdated $event): void
    {
        $row = SeatPerson::query()->find($event->userId);

        if ($row !== null && $row->anonymized_at !== null) {
            return;
        }

        $before = $row !== null && $row->shows_seat_publicly ? $row->username : null;
        $after = $event->showSeatPublicly ? $event->username : null;
        // The attendees' view (#817) prints the handle whatever the consent says.
        $handleChanged = $row === null || $row->username !== $event->username;

        SeatPerson::query()->updateOrCreate(
            ['user_id' => $event->userId],
            ['username' => $event->username, 'shows_seat_publicly' => $event->showSeatPublicly],
        );

        if ($before !== $after || $handleChanged) {
            $this->names->forgetEventsOf($event->userId);
        }
    }
}
