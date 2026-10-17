<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * A reschedule moves the event's occupying seat bookings with the window
 * (ADR-0020, #28). Bookings are made over the whole event window, so the
 * rows that still sit on the old window follow it; history rows stay.
 *
 * `rescheduleShift*` helpers are used by this file only.
 *
 * @return array{0: string, 1: ResourceEventWindow, 2: list<Konventix\Resources\Models\Resource>}
 */
function rescheduleShiftScene(string $brandId, int $places = 2): array
{
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $brandId, '2027-07-01 09:00:00', '2027-07-03 18:00:00', 'Europe/Berlin', 'SX', 'sx-'.Str::lower(Str::random(4)));
    $window = ResourceEventWindow::forEvent($brandId, $eventId);
    ['places' => $placeRows] = seatingPublishedPlan($eventId, seatingUnitType($eventId), $places);

    return [$eventId, $window, $placeRows];
}

function rescheduleShiftEvent(string $eventId, string $brandId, string $startsAt = '2027-08-05 10:00:00', string $endsAt = '2027-08-07 16:00:00'): void
{
    event(new EventRescheduled(eventId: $eventId, startsAt: $startsAt, endsAt: $endsAt, timezone: 'Europe/Berlin', brandId: $brandId));
}

function rescheduleShiftInterval(ResourceBooking $booking): array
{
    $booking->refresh();

    return [$booking->starts_at->utc()->format('Y-m-d H:i:s'), $booking->ends_at->utc()->format('Y-m-d H:i:s')];
}

it('moves confirmed and held bookings of the event to the new window', function (): void {
    $brand = $this->withBrand();
    [$eventId, $window, $places] = rescheduleShiftScene($brand->id);
    $confirmed = seatingBooking($places[0], $window, (string) Str::ulid());
    $held = seatingBooking($places[1], $window, (string) Str::ulid(), null, BookingState::Held);

    rescheduleShiftEvent($eventId, $brand->id);

    expect(rescheduleShiftInterval($confirmed))->toBe(['2027-08-05 08:00:00', '2027-08-07 14:00:00'])
        ->and(rescheduleShiftInterval($held))->toBe(['2027-08-05 08:00:00', '2027-08-07 14:00:00'])
        ->and(ResourceEventWindow::forEvent($brand->id, $eventId)->starts_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-08-05 08:00:00');
});

it('keeps released bookings and other events\' bookings where they were', function (): void {
    $brand = $this->withBrand();
    [$eventId, $window, $places] = rescheduleShiftScene($brand->id);
    [, $otherWindow, $otherPlaces] = rescheduleShiftScene($brand->id, 1);
    $released = seatingBooking($places[0], $window, (string) Str::ulid(), null, BookingState::Released);
    $moving = seatingBooking($places[1], $window, (string) Str::ulid());
    $other = seatingBooking($otherPlaces[0], $otherWindow, (string) Str::ulid());

    rescheduleShiftEvent($eventId, $brand->id);

    expect(rescheduleShiftInterval($released))->toBe(['2027-07-01 07:00:00', '2027-07-03 16:00:00'])
        ->and(rescheduleShiftInterval($other))->toBe(['2027-07-01 07:00:00', '2027-07-03 16:00:00'])
        ->and(rescheduleShiftInterval($moving))->toBe(['2027-08-05 08:00:00', '2027-08-07 14:00:00']);
});

it('moves nothing when the window does not change', function (): void {
    $brand = $this->withBrand();
    [$eventId, $window, $places] = rescheduleShiftScene($brand->id);
    $booking = seatingBooking($places[0], $window, (string) Str::ulid());
    $touched = $booking->fresh()->updated_at->toDateTimeString();

    $this->travel(5)->minutes();
    rescheduleShiftEvent($eventId, $brand->id, '2027-07-01 09:00:00', '2027-07-03 18:00:00');

    expect(rescheduleShiftInterval($booking))->toBe(['2027-07-01 07:00:00', '2027-07-03 16:00:00'])
        ->and($booking->updated_at->toDateTimeString())->toBe($touched);
});

it('creates the window on a replay and moves nothing', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $before = ResourceBooking::withoutBrandScope()->count();

    rescheduleShiftEvent($eventId, $brand->id);

    expect(ResourceEventWindow::forEvent($brand->id, $eventId)->starts_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-08-05 08:00:00')
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($before);
});

it('reschedules an event without bookings', function (): void {
    $brand = $this->withBrand();
    [$eventId] = rescheduleShiftScene($brand->id);

    rescheduleShiftEvent($eventId, $brand->id);

    expect(ResourceEventWindow::forEvent($brand->id, $eventId)->ends_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-08-07 14:00:00');
});
