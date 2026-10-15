<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Resources\Actions\ReleaseResourceBooking;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingStanding;

/**
 * `resources:replay-seats` (#103): announces every confirmed booking as
 * `ResourceBookingStanding`, never as `ResourceBookingConfirmed` (whose
 * metrics listener would count it again). Held and released bookings are not
 * announced; `--event` limits it to one event.
 */
it('announces confirmed bookings as standing, never as confirmed, and honours --event', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);
    $one = seatingPlaceRow($plan, $type, 'A-01');
    $two = seatingPlaceRow($plan, $type, 'A-02');
    $three = seatingPlaceRow($plan, $type, 'A-03');

    $kept = seatingOccupy($one);
    $released = seatingOccupy($two);
    app(ReleaseResourceBooking::class)->handle($released);
    seatingOccupy($three);

    Event::fake([ResourceBookingStanding::class, ResourceBookingConfirmed::class]);

    $this->artisan('resources:replay-seats', ['--event' => $eventId])->assertSuccessful();

    Event::assertNotDispatched(ResourceBookingConfirmed::class);
    Event::assertDispatchedTimes(ResourceBookingStanding::class, 2);
    Event::assertDispatched(
        ResourceBookingStanding::class,
        fn (ResourceBookingStanding $e): bool => $e->bookingId === $kept->id
            && $e->ref === 'A-01'
            && $e->resourceTypeId === $type->id
            && $e->resourceTypeName === $type->name
            && $e->eventId === $eventId
            && $e->registrationId === $kept->registration_id
            && $e->admissionId === null,
    );

    // Another event is not announced.
    $this->artisan('resources:replay-seats', ['--event' => (string) Str::ulid()])->assertSuccessful();
    Event::assertDispatchedTimes(ResourceBookingStanding::class, 2);
});
