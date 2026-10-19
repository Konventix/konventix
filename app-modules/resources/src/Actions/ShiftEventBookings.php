<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;

/**
 * Every booking is made for its event's whole window (FulfilResourceClaims,
 * AssignPlacesToRegistration, ...), so a reschedule moves the event's
 * occupying bookings with the window (ADR-0020, #28). Only rows that still
 * sit on the old window move; released, expired and cancelled rows keep
 * the interval they had. One resource holds at most one occupying exclusive
 * booking and belongs to one event, so on consistent data the move cannot
 * trip `resource_bookings_no_overlap`. It can when a resource still carries
 * an occupying booking left on an older window by a pre-#28 reschedule: that
 * row is not moved, may overlap the new window, and the reschedule then
 * rolls back as a whole. It is one UPDATE, so the constraint sees the moved
 * set as a whole.
 *
 * Runs inside the reschedule's transaction: the move commits or rolls back
 * with the reschedule.
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action. No person dispatches it on
 * its own; the seat Actions call it with `->handle()` and the listeners and
 * commands dispatch it as their named system actor.
 */
final class ShiftEventBookings implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(
        string $brandId,
        string $eventId,
        CarbonInterface $fromStartsAt,
        CarbonInterface $fromEndsAt,
        string $toStartsAt,
        string $toEndsAt,
    ): int {
        $moved = ResourceBooking::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('state', BookingState::occupyingValues())
            ->where('starts_at', $fromStartsAt->copy()->utc()->format('Y-m-d H:i:s'))
            ->where('ends_at', $fromEndsAt->copy()->utc()->format('Y-m-d H:i:s'))
            ->whereIn('resource_id', Resource::withoutBrandScope()
                ->select('id')
                ->whereIn('resource_type_id', ResourceType::withoutBrandScope()
                    ->select('id')
                    ->where('brand_id', $brandId)
                    ->where('event_id', $eventId)))
            ->update(['starts_at' => $toStartsAt, 'ends_at' => $toEndsAt, 'updated_at' => now()]);

        if ($moved > 0) {
            Log::info('resources.bookings_shifted', ['event_id' => $eventId, 'brand_id' => $brandId, 'bookings' => $moved]);
        }

        return $moved;
    }
}
