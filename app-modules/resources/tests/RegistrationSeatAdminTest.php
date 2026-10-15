<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Spatie\Permission\PermissionRegistrar;

/**
 * #279 task 5: the "Sitzplatz" card on the registration console page (the
 * `registration.admin.show` contribution) and the booking-level endpoints
 * behind its Umsetzen / Freigeben actions. Rows are created before the
 * admin-host request (.ai/rules/seating.md).
 */
function registrationSeatUrl(string $path): string
{
    return 'http://admin.seating.test/admin'.$path;
}

/**
 * A placed claim of one seat on A-01 of a three-seat plan, plus B-03.
 *
 * @return array{0: string, 1: ResourceType, 2: array, 3: ResourceClaim, 4: ResourceBooking, 5: Konventix\Resources\Models\Resource}
 */
function registrationSeatScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $plan = seatingPublishedPlan($eventId, $type, 3);
    $target = seatingPlaceRow($plan['plan'], $type, 'B-03');
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $claim->registration_id, $claim);

    return [$eventId, $type, $plan, $claim, $booking, $target];
}

/**
 * @return array<string, mixed>|null
 */
function registrationSeatCard(Brand $brand, ResourceClaim $claim): ?array
{
    return app(BrandContext::class)->withBrand($brand, fn () => app(SlotRegistry::class)
        ->for('registration.admin.show', ['registrationId' => $claim->registration_id, 'brandId' => $brand->getKey(), 'eventId' => $claim->event_id])
        ->firstWhere('component', 'resources/RegistrationSeatCard')['props']['card'] ?? null);
}

it('shows the seat on A-01 with its zone and ticket holder in the card props', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, , $plan, $claim, $booking] = registrationSeatScene($brand);
    $holder = User::factory()->create(['name' => 'Hans Halter']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $holder->getKey()]);
    $admission = seatingAdmission($claim->registration_id, $eventId, $holder->id);
    $booking->forceFill(['admission_id' => $admission->id])->save();
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf', 'resources.release-bookings']);

    $this->actingAs($admin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $card = registrationSeatCard($brand, $claim);

    expect($card['claimId'])->toBe($claim->id)
        ->and($card['claimState'])->toBe('placed')
        ->and($card['quantity'])->toBe(1)
        ->and($card['seatingMode'])->toBe('pick')
        ->and($card['seats'])->toHaveCount(1)
        ->and($card['seats'][0]['bookingId'])->toBe($booking->id)
        ->and($card['seats'][0]['ref'])->toBe('A-01')
        ->and($card['seats'][0]['zone'])->toBe('Hall')
        ->and($card['seats'][0]['admissionId'])->toBe($admission->id)
        ->and($card['seats'][0]['holderName'])->toBe('Hans Halter')
        ->and($card['admissions'])->toBe([['id' => $admission->id, 'holderName' => 'Hans Halter']])
        ->and($card['canMove'])->toBeTrue()
        ->and($card['canRelease'])->toBeTrue()
        ->and($card['canPlace'])->toBeTrue();
});

it('has no card for a registration without a live claim', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type] = registrationSeatScene($brand);
    $released = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1, ClaimState::Released);
    [, $admin] = seatingOperator();

    $this->actingAs($admin);

    expect(registrationSeatCard($brand, $released))->toBeNull();
});

it('lets the card props carry the missing capabilities as false', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , , $claim] = registrationSeatScene($brand);
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($admin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $card = registrationSeatCard($brand, $claim);

    expect($card['canMove'])->toBeFalse()
        ->and($card['canRelease'])->toBeFalse()
        ->and($card['canPlace'])->toBeFalse();
});

it('moves the seat from A-01 to B-03 over HTTP', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $plan, $claim, $booking, $target] = registrationSeatScene($brand);
    [, $admin] = seatingOperator();

    $this->actingAs($admin)->post(registrationSeatUrl("/seating/bookings/{$booking->id}/transfer"), ['placeId' => $target->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('resource_id')->all();

    expect($live)->toBe([$target->id])
        ->and($booking->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('refuses an occupied target with its ref and changes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , $plan, $claim, $booking, $target] = registrationSeatScene($brand);
    seatingOccupy($target);
    [, $admin] = seatingOperator();

    $this->actingAs($admin)->post(registrationSeatUrl("/seating/bookings/{$booking->id}/transfer"), ['placeId' => $target->id])
        ->assertSessionHasErrors('placeIds');

    expect(session('errors')->first('placeIds'))->toContain('B-03')
        ->and($booking->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('releases the seat and sets the claim unplaced', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [, , , $claim, $booking] = registrationSeatScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.release-bookings']);

    $this->actingAs($admin)->delete(registrationSeatUrl("/seating/bookings/{$booking->id}"))
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($booking->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('offers the free eligible places of the booking claim, without its own place', function (): void {
    $brand = $this->withBrand();
    [, , $plan, , $booking, $target] = registrationSeatScene($brand);
    seatingOccupy($plan['places'][1]);
    [, $admin] = seatingOperator();

    $response = $this->actingAs($admin)->getJson(registrationSeatUrl("/seating/bookings/{$booking->id}/options"))->assertOk();
    $ids = collect($response->json('places'))->pluck('id')->all();

    expect($ids)->toContain($plan['places'][2]->id, $target->id)
        ->and($ids)->not->toContain($plan['places'][0]->id, $plan['places'][1]->id)
        ->and($response->json('places.0'))->toHaveKeys(['id', 'ref', 'label', 'zone', 'category']);
});

it('403s each booking endpoint without its capability', function (): void {
    $brand = $this->withBrand();
    [, , , , $booking, $target] = registrationSeatScene($brand);
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)->post(registrationSeatUrl("/seating/bookings/{$booking->id}/transfer"), ['placeId' => $target->id])->assertForbidden();
    $this->actingAs($viewer)->delete(registrationSeatUrl("/seating/bookings/{$booking->id}"))->assertForbidden();
    $this->actingAs($viewer)->getJson(registrationSeatUrl("/seating/bookings/{$booking->id}/options"))->assertForbidden();
});

it('404s a booking of a brand outside the console scope', function (): void {
    $brand = $this->withBrand();
    [, , , , $booking, $target] = registrationSeatScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf', 'resources.release-bookings']);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'rs-foreign']);
    ResourceBooking::withoutBrandScope()->whereKey($booking->id)->update(['brand_id' => $foreign->getKey()]);

    $this->actingAs($admin)->post(registrationSeatUrl("/seating/bookings/{$booking->id}/transfer"), ['placeId' => $target->id])->assertNotFound();
    $this->actingAs($admin)->delete(registrationSeatUrl("/seating/bookings/{$booking->id}"))->assertNotFound();
    $this->actingAs($admin)->getJson(registrationSeatUrl("/seating/bookings/{$booking->id}/options"))->assertNotFound();
});
