<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Konventix\Resources\Actions\ComputePlanAvailability;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\PlaceState;

beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

it('serves the shared map for three seconds and then refreshes', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatPickScene($brand, places: 2);
    $action = app(ComputePlanAvailability::class);
    $action->handle($scene['claim']);

    seatingBooking($scene['places'][0], $scene['window'], (string) Str::ulid());

    expect($action->handle($scene['claim'])->places[$scene['places'][0]->getKey()])->toBe(PlaceState::Free);

    $this->travel(4)->seconds();
    expect($action->handle($scene['claim'])->places[$scene['places'][0]->getKey()])->toBe(PlaceState::Booked);
});

it('shows the viewer\'s own pick at once and a release at once, and keeps it private from another viewer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatPickScene($brand, places: 2);
    $other = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) $scene['user']->getKey(), [$scene['type']->getKey()], 1);
    $action = app(ComputePlanAvailability::class);
    $action->handle($scene['claim']);
    $id = $scene['places'][0]->getKey();

    $booking = seatingBooking($scene['places'][0], $scene['window'], $scene['registrationId'], $scene['claim']);
    expect($action->handle($scene['claim'])->places[$id])->toBe(PlaceState::Mine);

    $this->travel(4)->seconds();
    expect($action->handle($other)->places[$id])->toBe(PlaceState::Booked);   // cache now says "booked"
    $booking->forceFill(['state' => BookingState::Released])->save();         // released right now

    expect($action->handle($scene['claim'])->places[$id])->toBe(PlaceState::Free)
        ->and($action->handle($other)->places[$id])->toBe(PlaceState::Booked); // other viewer lags at most 3 s
});

it('reads the place tables only on a cold map', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatPickScene($brand, places: 3);
    $action = app(ComputePlanAvailability::class);
    $action->handle($scene['claim']);

    $warm = queryBudgetQueries(fn () => $action->handle($scene['claim']));

    expect($warm)->toHaveCount(1)
        ->and($warm[0])->toContain('resource_bookings');
});
