<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Detaches a venue from an event (D-EVT-15). Detaching the primary leaves
 * the event with no primary until an operator promotes another — an
 * explicit decision, not an implicit "oldest becomes primary".
 */
final class UnassignVenue implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::UpdateEvent;
    }

    /** R19: the event's brand, and the venue's, must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Event $event, Venue $venue): Event
    {
        return DB::transaction(function () use ($event, $venue): Event {
            $event->venues()->detach($venue->id);

            event(new VenueUnassigned(
                eventId: $event->id,
                venueId: $venue->id,
                brandId: $event->brand_id,
            ));

            EventStateChangeRecorded::dispatch('event.venue-unassigned', $event->id, $event->brand_id, ['venueId' => $venue->id]);

            return $event->refresh();
        });
    }
}
