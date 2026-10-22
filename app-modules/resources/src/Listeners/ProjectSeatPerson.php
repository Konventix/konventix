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
 * A row exists only for a person who opted in at some point: an account that
 * never did has none, which reads as "has not agreed", and the many profile
 * saves of people who never touched the box write nothing. Upsert semantics
 * make it idempotent and replayable (`identity:replay-profiles`).
 *
 * When what the plan would print changes — the person agrees, withdraws or
 * renames themselves while agreeing — the cached answers of their events are
 * dropped (`PublicSeatNames::forgetEventsOf()`), so the new state is the next
 * read, not the next TTL. A save that changes nothing visible bumps nothing.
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

        if ($row === null && ! $event->showSeatPublicly) {
            return;
        }

        $before = $row !== null && $row->shows_seat_publicly ? $row->username : null;
        $after = $event->showSeatPublicly ? $event->username : null;

        SeatPerson::query()->updateOrCreate(
            ['user_id' => $event->userId],
            ['username' => $event->username, 'shows_seat_publicly' => $event->showSeatPublicly],
        );

        if ($before !== $after) {
            $this->names->forgetEventsOf($event->userId);
        }
    }
}
