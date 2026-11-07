<?php

declare(strict_types=1);

namespace Konventix\Event\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Events\EventStateChangeRecorded;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Attaches a venue to an event (D-EVT-15: many venues, one primary).
 * Making a venue primary demotes the previous primary — exactly one
 * primary exists whenever any assignment is primary; zero venues stays a
 * legal state (online-only).
 *
 * An event may only be assigned venues of its own brand. The console finds
 * both rows outside the ambient scope (ADR-0029), so the invariant is
 * checked here rather than assumed by a controller (R19).
 */
final class AssignVenue implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Event $event, Venue $venue, bool $isPrimary = false): Event
    {
        if ($event->brand_id !== $venue->brand_id) {
            throw ValidationException::withMessages([
                'venue_id' => __('This venue belongs to a different brand than the event.'),
            ]);
        }

        return DB::transaction(function () use ($event, $venue, $isPrimary): Event {
            if ($isPrimary) {
                $event->venues()->newPivotStatement()
                    ->where('event_id', $event->id)
                    ->update(['is_primary' => false]);
            }

            $event->venues()->syncWithoutDetaching([
                $venue->id => ['is_primary' => $isPrimary, 'brand_id' => $event->brand_id],
            ]);

            event(new VenueAssigned(
                eventId: $event->id,
                venueId: $venue->id,
                brandId: $event->brand_id,
                name: $venue->name,
                city: $venue->city,
                isPrimary: $isPrimary,
            ));

            EventStateChangeRecorded::dispatch('event.venue-assigned', $event->id, $event->brand_id, ['venueId' => $venue->id, 'isPrimary' => $isPrimary]);

            return $event->refresh();
        });
    }
}
