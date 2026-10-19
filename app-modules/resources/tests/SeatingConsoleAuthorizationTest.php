<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\SeatBookingsAdminQuery;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;

/**
 * ADR-0015 for the seat console (addendum §2.2, §2.3, Task 5): the finder
 * order of §5 #4, the Queries' capability and narrowing, `canPlace` and
 * `canRelease` from capabilities, the release part of `PlaceClaimForOperator`
 * (R15) and the 403 of a place posted without it. The Actions' own denials
 * are pinned beside their allow cases in OperatorPlacementTest,
 * TransferResourceBookingTest and OperatorTeamSeatOperationsTest.
 *
 * Helpers are prefixed `seatAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function seatAuthUrl(string $path): string
{
    return 'http://admin.seating.test/admin'.$path;
}

/**
 * One event with one unplaced claim and a published plan.
 *
 * @return array{0: string, 1: ResourceType, 2: array, 3: ResourceClaim}
 */
function seatAuthScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $plan = seatingPublishedPlan($eventId, $type, 3);
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 1);

    return [$eventId, $type, $plan, $claim];
}

it('answers 403 to book-on-behalf without view-resources when placing (the claim Query comes first)', function (): void {
    $brand = $this->withBrand();
    [, , $plan, $claim] = seatAuthScene($brand);
    [, $desk] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf']);

    $this->actingAs($desk)->post(seatAuthUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [['admissionId' => null, 'placeId' => $plan['places'][0]->id]],
    ])->assertForbidden();

    expect($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('answers 404 to a viewer with book-on-behalf for an unknown claim or booking id', function (): void {
    $this->withBrand();
    [, $desk] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf', 'resources.release-bookings']);
    $ulid = (string) Str::ulid();

    $this->actingAs($desk)->getJson(seatAuthUrl("/seating/claims/{$ulid}/options"))->assertNotFound();
    $this->actingAs($desk)->getJson(seatAuthUrl("/seating/bookings/{$ulid}/options"))->assertNotFound();
    $this->actingAs($desk)->post(seatAuthUrl("/seating/bookings/{$ulid}/transfer"), ['placeId' => $ulid])->assertNotFound();
    $this->actingAs($desk)->delete(seatAuthUrl("/seating/bookings/{$ulid}"))->assertNotFound();
});

it('answers 404, not 403, to a viewer without the write capability for an unknown claim', function (): void {
    $this->withBrand();
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $ulid = (string) Str::ulid();

    $this->actingAs($viewer)->post(seatAuthUrl("/seating/claims/{$ulid}/place"), ['assignments' => []])->assertNotFound();
});

it('answers 403 to the booking endpoints for a viewer who may not move or release', function (): void {
    $brand = $this->withBrand();
    [, , $plan, $claim] = seatAuthScene($brand);
    $booking = seatingBooking($plan['places'][0], seatingWindow($claim->event_id), $claim->registration_id, $claim);
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)->getJson(seatAuthUrl("/seating/bookings/{$booking->id}/options"))->assertForbidden();
    $this->actingAs($viewer)->post(seatAuthUrl("/seating/bookings/{$booking->id}/transfer"), ['placeId' => $plan['places'][1]->id])->assertForbidden();
    $this->actingAs($viewer)->delete(seatAuthUrl("/seating/bookings/{$booking->id}"))->assertForbidden();
});

it('answers 403 to a place that frees tickets without release-bookings (R15)', function (): void {
    $brand = $this->withBrand();
    [, , , $claim] = seatAuthScene($brand);
    [, $desk] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);

    $this->actingAs($desk)->post(seatAuthUrl("/seating/claims/{$claim->id}/place"), [
        'assignments' => [],
        'releaseAdmissionIds' => [(string) Str::ulid()],
    ])->assertForbidden();
});

it('shows the unplaced page buttons by capability: canRelease without canPlace', function (): void {
    $brand = $this->withBrand();
    [$eventId] = seatAuthScene($brand);
    [, $desk] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.release-bookings']);

    $this->actingAs($desk)->get(seatAuthUrl("/events/{$eventId}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canPlace', false)
            ->where('canRelease', true));
});

it('asks release-bookings for a placement only when it frees tickets (book-on-behalf alone)', function (): void {
    $brand = $this->withBrand();
    [, , $plan, $claim] = seatAuthScene($brand);
    [$operator, $desk] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf']);
    resourcesConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);
    $placing = new OperatorPlacementData([['admissionId' => null, 'placeId' => $plan['places'][0]->id]], []);
    $freeing = new OperatorPlacementData([], [(string) Str::ulid()]);

    expect($dispatcher->can(PlaceClaimForOperator::class, $claim, $placing, (string) $desk->getKey()))->toBeTrue()
        ->and($dispatcher->can(PlaceClaimForOperator::class, $claim, $freeing, (string) $desk->getKey()))->toBeFalse();
});

it('asks release-bookings for a placement only when it frees tickets (both capabilities)', function (): void {
    $brand = $this->withBrand();
    [, , , $claim] = seatAuthScene($brand);
    [$operator, $desk] = seatingOperator(['platform.access-admin', 'resources.book-on-behalf', 'resources.release-bookings']);
    resourcesConsoleSignIn($operator, $desk);

    expect(app(ActionDispatcher::class)->can(
        PlaceClaimForOperator::class,
        $claim,
        new OperatorPlacementData([], [(string) Str::ulid()]),
        (string) $desk->getKey(),
    ))->toBeTrue();
});

it('narrows SeatClaimsAdminQuery to the console scope of a brand user', function (): void {
    [$operator] = seatingOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sa-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sa-b']);
    $this->withBrand($a);
    $mine = seatingClaim(seatingEventWindow($a), (string) Str::ulid(), (string) Str::ulid(), [(string) Str::ulid()], 1);
    $this->withBrand($b);
    seatingClaim(seatingEventWindow($b), (string) Str::ulid(), (string) Str::ulid(), [(string) Str::ulid()], 1);
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());

    $ids = app(ActionDispatcher::class)->query(SeatClaimsAdminQuery::class, [$a->getKey(), $b->getKey()])->pluck('id')->all();

    expect($ids)->toBe([$mine->id]);
});

it('refuses the two seat Queries without view-resources, logged', function (string $query): void {
    $this->withBrand();
    [$operator, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $planner);
    Log::spy();

    expect(fn () => app(ActionDispatcher::class)->query($query, []))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged($query);
})->with([
    'claims' => [SeatClaimsAdminQuery::class],
    'bookings' => [SeatBookingsAdminQuery::class],
]);
