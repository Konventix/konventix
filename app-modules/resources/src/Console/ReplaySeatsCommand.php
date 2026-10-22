<?php

declare(strict_types=1);

namespace Konventix\Resources\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Events\ResourceBookingStanding;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer lowercases it.
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Support\PlaceSeatRow;

/**
 * Announces every confirmed booking again as `ResourceBookingStanding` (#103):
 * the backfill for Admission's `admission_seats` and
 * `admission_registration_seats`, the same shape as `event:replay-details` and
 * `admission:replay-presence`. It carries the booking's current values, so it
 * fills seats placed before the projection existed and the seat category's
 * name on older rows.
 *
 * Idempotent: both projections upsert by booking (registration level) or
 * admission (ticket level). It is deliberately not a replay of
 * `ResourceBookingConfirmed`: that event's metrics listener would count every
 * seat again. Held, expired and released bookings are not announced, and an
 * operator reservation is skipped by the projection itself.
 */
final class ReplaySeatsCommand extends Command
{
    protected $signature = 'resources:replay-seats
        {--event= : Limit to one event by ULID instead of every confirmed booking}
        {--chunk=200 : Rows per database round trip}';

    protected $description = 'Re-announce confirmed bookings so Admission rebuilds its seat projections';

    public function handle(): int
    {
        $only = $this->option('event');
        $only = is_string($only) && $only !== '' ? $only : null;
        $chunk = max(1, (int) $this->option('chunk'));

        $query = ResourceBooking::withoutBrandScope()->where('state', BookingState::Confirmed->value);

        if ($only !== null) {
            $query->whereIn('resource_id', BookableResource::withoutBrandScope()
                ->whereIn('resource_type_id', ResourceType::withoutBrandScope()->where('event_id', $only)->select('id'))
                ->select('id'));
        }

        $replayed = 0;
        /** @var array<string, BookableResource> $resources */
        $resources = [];
        /** @var array<string, ResourceType> $types */
        $types = [];

        $query->orderBy('id')->chunkById($chunk, function (Collection $bookings) use (&$replayed, &$resources, &$types): void {
            /** @var ResourceBooking $booking */
            foreach ($bookings as $booking) {
                $resource = $resources[$booking->resource_id] ??= $booking->resourceUnscoped();
                $type = $types[$resource->resource_type_id] ??= $resource->resourceTypeUnscoped();

                $row = PlaceSeatRow::of($resource);

                event(new ResourceBookingStanding(
                    bookingId: $booking->id,
                    resourceId: $booking->resource_id,
                    brandId: $booking->brand_id,
                    holderType: $booking->holder_type,
                    holderId: $booking->holder_id,
                    registrationId: $booking->registration_id,
                    quantity: $booking->quantity,
                    startsAt: $booking->starts_at->toIso8601String(),
                    endsAt: $booking->ends_at->toIso8601String(),
                    confirmedAt: ($booking->updated_at ?? now())->toIso8601String(),
                    eventId: $type->event_id,
                    resourceTypeId: $type->id,
                    claimId: $booking->claim_id,
                    label: $booking->label ?? $resource->label,
                    ref: $resource->ref,
                    admissionId: $booking->admission_id,
                    resourceTypeName: $type->name,
                    seatRowId: $row['id'],
                    seatRowLabel: $row['label'],
                ));

                $replayed++;
            }
        });

        $this->components->info("Announced {$replayed} confirmed booking(s).");

        return self::SUCCESS;
    }
}
