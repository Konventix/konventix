<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

/**
 * #279 task 4: the console's "Ohne Sitzplatz" page per event, the options
 * JSON behind the placement dialog and the place endpoint. Rows are created
 * before the admin-host request (.ai/rules/seating.md).
 */
function seatingAdminUrl(string $path): string
{
    return 'http://admin.seating.test/admin'.$path;
}

/**
 * @return array{0: string, 1: ResourceType, 2: array{plan: Plan, places: list<resource>}}
 */
function seatingAdminScene(Brand $brand, int $places = 3): array
{
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);

    return [$eventId, $type, seatingPublishedPlan($eventId, $type, $places)];
}

it('lists the unplaced claims of the event with names and categories, and no placed, released or foreign ones', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);
    $buyer = User::factory()->create(['name' => 'Berta Beispiel']);
    $holder = User::factory()->create(['name' => 'Hans Halter']);
    foreach ([$buyer, $holder] as $member) {
        BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);
    }
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, $buyer->id, [$type->id], 2);
    seatingAdmission($registrationId, $eventId, $holder->id);
    seatingAdmission($registrationId, $eventId, state: ResourceAdmission::STATE_REVOKED);

    $placed = seatingClaim($eventId, (string) Str::ulid(), $buyer->id, [$type->id], 1, ClaimState::Placed);
    seatingBooking($plan['places'][0], seatingWindow($eventId), $placed->registration_id, $placed);
    seatingClaim($eventId, (string) Str::ulid(), $buyer->id, [$type->id], 1, ClaimState::Released);
    $otherEvent = seatingEventWindow($brand);
    seatingClaim($otherEvent, (string) Str::ulid(), $buyer->id, [$type->id], 1);

    $this->actingAs($admin)->get(seatingAdminUrl("/events/{$eventId}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/Unplaced')
            ->where('event.id', $eventId)
            ->where('canPlace', true)
            ->has('claims', 1)
            ->where('claims.0.id', $claim->id)
            ->where('claims.0.registrantName', 'Berta Beispiel')
            ->where('claims.0.registrationUrl', null)
            ->where('claims.0.quantity', 2)
            ->where('claims.0.seatingMode', 'pick')
            ->where('claims.0.categoryNames', ['Standard'])
            ->where('claims.0.partial', false)
            ->has('claims.0.admissions', 1)
            ->where('claims.0.admissions.0.holderName', 'Hans Halter'));
});

it('links the person to the registration only for a viewer who may open registrations', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'registration.view-registrations']);
    $registrationId = (string) Str::ulid();
    seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1);

    $this->actingAs($admin)->get(seatingAdminUrl("/events/{$eventId}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('claims.0.registrationUrl', route('admin.registrations.show', $registrationId)));
});

it('lists only the claim\'s own tickets on the unplaced page', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $registrationId = (string) Str::ulid();
    $original = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $first = seatingAdmission($registrationId, $eventId);
    $second = seatingAdmission($registrationId, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $registrationId, $original);
    $booking->forceFill(['admission_id' => $first->id])->save();
    $amendment = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Unplaced, amendmentId: (string) Str::ulid());

    $this->actingAs($admin)->get(seatingAdminUrl("/events/{$eventId}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('claims', 1)
            ->where('claims.0.id', $amendment->id)
            ->has('claims.0.admissions', 1)
            ->where('claims.0.admissions.0.id', $second->id));
});

it('lists a partially placed claim with the partial flag', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    seatingBooking($plan['places'][0], seatingWindow($eventId), $claim->registration_id, $claim);
    $full = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    seatingBooking($plan['places'][1], seatingWindow($eventId), $full->registration_id, $full);

    $this->actingAs($admin)->get(seatingAdminUrl("/events/{$eventId}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('claims', 1)
            ->where('claims.0.id', $claim->id)
            ->where('claims.0.partial', true)
            ->where('canPlace', false));
});

it('403s the unplaced page without view-resources', function (): void {
    $brand = $this->withBrand();
    [$eventId] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin']);

    $this->actingAs($admin)->get(seatingAdminUrl("/events/{$eventId}/seating/unplaced"))->assertForbidden();
});

it('offers only free eligible places and the claims own current places', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand, 5);
    [, $admin] = seatingOperator();
    $otherType = ResourceType::factory()->forEvent($eventId)->create();
    $foreignCategory = seatingPlaceRow($plan['plan'], $otherType, 'B-01');
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    $own = seatingBooking($plan['places'][0], seatingWindow($eventId), $claim->registration_id, $claim);
    seatingOccupy($plan['places'][1]);
    $plan['places'][2]->forceFill(['blocked' => true])->save();

    $response = $this->actingAs($admin)->getJson(seatingAdminUrl("/seating/claims/{$claim->id}/options"))->assertOk();
    $ids = collect($response->json('places'))->pluck('id')->all();

    expect($ids)->toContain($plan['places'][3]->id, $plan['places'][4]->id)
        ->and($ids)->not->toContain($plan['places'][1]->id, $plan['places'][2]->id, $foreignCategory->id)
        ->and($response->json('places.0'))->toHaveKeys(['id', 'ref', 'label', 'zone', 'category'])
        ->and($response->json('places.0.zone'))->toBe('Hall')
        ->and($response->json('places.0.category'))->toBe('Standard')
        ->and($response->json('current'))->toBe([
            ['placeId' => $plan['places'][0]->id, 'ref' => 'A-01', 'zone' => 'Hall', 'category' => 'Standard', 'admissionId' => null],
        ]);
});

it('places a claim and flashes the toast', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $plan['places'][0]->id]],
    ])->assertRedirect()->assertSessionHas('inertia.flash_data.toast.message', 'Place assigned.');

    expect($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('resource_id', $plan['places'][0]->id)->exists())->toBeTrue();
});

it('names the ref in a placeIds error when the target is occupied', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);
    seatingOccupy($plan['places'][0]);

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $plan['places'][0]->id]],
    ])->assertSessionHasErrors('placeIds');

    expect(session('errors')->first('placeIds'))->toContain('A-01')
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('keeps the current place booked when a partially placed claim submits current plus new', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    seatingBooking($plan['places'][0], seatingWindow($eventId), $claim->registration_id, $claim);

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [
            ['admissionId' => null, 'placeId' => $plan['places'][0]->id],
            ['admissionId' => null, 'placeId' => $plan['places'][1]->id],
        ],
    ])->assertRedirect();

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('resource_id')->all();

    expect($live)->toHaveCount(2)->toContain($plan['places'][0]->id, $plan['places'][1]->id);
});

it('prefills ticket-level options with each admissions current place', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    $admission = seatingAdmission($registrationId, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $registrationId, $claim);
    $booking->forceFill(['admission_id' => $admission->id])->save();

    $this->actingAs($admin)->getJson(seatingAdminUrl("/seating/claims/{$claim->id}/options"))
        ->assertOk()
        ->assertJsonPath('current.0.admissionId', $admission->id)
        ->assertJsonPath('current.0.placeId', $plan['places'][0]->id);
});

it('refuses placing and options without book-on-behalf', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $plan['places'][0]->id]],
    ])->assertForbidden();
    $this->actingAs($admin)->getJson(seatingAdminUrl("/seating/claims/{$claim->id}/options"))->assertForbidden();
});

it('404s a claim of a brand outside the console scope', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'sa-foreign']);
    ResourceClaim::withoutBrandScope()->whereKey($claim->id)->update(['brand_id' => $foreign->getKey()]);

    $this->actingAs($admin)->getJson(seatingAdminUrl("/seating/claims/{$claim->id}/options"))->assertNotFound();
    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $plan['places'][0]->id]],
    ])->assertNotFound();
});

it('carries the unplaced count in the seat stats', function (): void {
    $brand = $this->withBrand();
    [$eventId, $type] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);
    seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);
    seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1, ClaimState::Released);

    $this->actingAs($admin)->getJson(seatingAdminUrl("/events/{$eventId}/seat-stats"))
        ->assertOk()
        ->assertJsonPath('unplaced', 2);
});

it('places a quantity-2 claim with one ticket as a ticket seat plus an extra seat', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 2);
    $admission = seatingAdmission($registrationId, $eventId);

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [
            ['admissionId' => $admission->id, 'placeId' => $plan['places'][0]->id],
            ['admissionId' => null, 'placeId' => $plan['places'][1]->id],
        ],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $live = ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id');

    expect($live)->toHaveCount(2)
        ->and($live[$plan['places'][0]->id])->toBe($admission->id)
        ->and($live[$plan['places'][1]->id])->toBeNull();
});

it('offers a pre-binding unbound seat of a ticket-level claim as current, with zone and category, and keeps it when unchanged', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $admission = seatingAdmission($registrationId, $eventId);
    seatingBooking($plan['places'][0], seatingWindow($eventId), $registrationId, $claim);

    $this->actingAs($admin)->getJson(seatingAdminUrl("/seating/claims/{$claim->id}/options"))
        ->assertOk()
        ->assertJsonPath('current.0.placeId', $plan['places'][0]->id)
        ->assertJsonPath('current.0.admissionId', null)
        ->assertJsonPath('current.0.zone', 'Hall')
        ->assertJsonPath('current.0.category', 'Standard');

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => $admission->id, 'placeId' => $plan['places'][0]->id]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id')->all())
        ->toBe([$plan['places'][0]->id => $admission->id]);
});

it('posts a release-only placement', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf', 'resources.release-bookings']);
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $ticket = seatingAdmission($registrationId, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $registrationId, $claim);
    $booking->forceFill(['admission_id' => $ticket->id])->save();

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [],
        'releaseAdmissionIds' => [$ticket->id],
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('inertia.flash_data.toast.message', 'Seat released.');

    expect($booking->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('swaps the seats of a fully seated claim through the endpoint', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = seatingAdminScene($brand);
    [, $admin] = seatingOperator();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    $t1 = seatingAdmission($registrationId, $eventId);
    $t2 = seatingAdmission($registrationId, $eventId);
    $window = seatingWindow($eventId);
    seatingBooking($plan['places'][0], $window, $registrationId, $claim)->forceFill(['admission_id' => $t1->id])->save();
    seatingBooking($plan['places'][1], $window, $registrationId, $claim)->forceFill(['admission_id' => $t2->id])->save();

    $this->actingAs($admin)->post(seatingAdminUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [
            ['admissionId' => $t1->id, 'placeId' => $plan['places'][1]->id],
            ['admissionId' => $t2->id, 'placeId' => $plan['places'][0]->id],
        ],
    ])->assertRedirect()->assertSessionHasNoErrors();

    // Keyed by place, compared without the rows' order (no ORDER BY): the swap, not the read order, is what is pinned.
    expect(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->whereIn('state', BookingState::occupyingValues())->pluck('admission_id', 'resource_id')->all())
        ->toEqual([$plan['places'][1]->id => $t1->id, $plan['places'][0]->id => $t2->id]);
});
