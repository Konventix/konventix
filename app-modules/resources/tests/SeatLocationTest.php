<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\SeatLocationQuery;
use Konventix\Resources\Support\BuildSeatLocatorSlot;

/**
 * F3c (D-RES-04): which places belong to a ticket or to a person — the answer
 * the admission and competition check-in desks point at on the plan — and the
 * plan view's prop as JSON for the places it is embedded in. Admin-host
 * requests resolve no brand, so every row is created before the request
 * (.ai/rules/tests.md). Helpers are prefixed `seatLocation`.
 */
const SEAT_LOCATION_VIEWER = ['platform.access-admin', 'resources.view-resources'];

/**
 * An event with a published plan "Hall A": a zone "North" holding places
 * A-02, A-10 and A-01 (so the natural order is visible), plus B-01 outside
 * any zone, one category "Standard".
 *
 * @return array{eventId: string, plan: Plan, type: ResourceType, places: array<string, string>, window: ResourceEventWindow}
 */
function seatLocationScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand, 'SXLan 2027');
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $plan = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A']);
    $zoneId = (string) Str::ulid();

    seatingSave($plan, seatingDocument([
        seatingZone(['id' => $zoneId, 'ref' => 'north', 'label' => 'North']),
        seatingPlace($type->id, 'A-02', ['parentId' => $zoneId, 'x' => 1000, 'y' => 1000]),
        seatingPlace($type->id, 'A-10', ['parentId' => $zoneId, 'x' => 2000, 'y' => 1000]),
        seatingPlace($type->id, 'A-01', ['parentId' => $zoneId, 'x' => 3000, 'y' => 1000]),
        seatingPlace($type->id, 'B-01', ['x' => 4000, 'y' => 1000]),
    ]));
    app(PublishPlan::class)->handle($plan);

    return [
        'eventId' => $eventId,
        'plan' => $plan,
        'type' => $type,
        'places' => seatingPlaces($plan)->pluck('id', 'ref')->all(),
        'window' => seatingWindow($eventId),
    ];
}

/**
 * A booking of `$placeRef`, as the Actions leave it: the registration's, the
 * claim's and — when given — bound to a ticket.
 *
 * @param  array{eventId: string, plan: Plan, type: ResourceType, places: array<string, string>, window: ResourceEventWindow}  $scene
 */
function seatLocationBook(array $scene, string $placeRef, ResourceClaim $claim, ?ResourceAdmission $admission = null): ResourceBooking
{
    $place = seatingPlaces($scene['plan'])->get($scene['places'][$placeRef]);
    $booking = seatingBooking($place, $scene['window'], $claim->registration_id, $claim);

    if ($admission !== null) {
        $booking->forceFill(['admission_id' => $admission->id])->save();
    }

    return $booking;
}

/**
 * @param  array{eventId: string, plan: Plan, type: ResourceType, places: array<string, string>, window: ResourceEventWindow}  $scene
 * @return array{claim: ResourceClaim, registrationId: string, registrant: User}
 */
function seatLocationRegistration(array $scene, int $quantity = 2): array
{
    $registrant = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, $registrant->id, [$scene['type']->id], $quantity);

    return ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant];
}

function seatLocationUrl(string $eventId, array $query = []): string
{
    return "http://admin.seating.test/admin/events/{$eventId}/seating/seats".($query === [] ? '' : '?'.http_build_query($query));
}

/** @return list<string> */
function seatLocationRefs(array $entry): array
{
    return array_map(fn (array $place): string => $place['ref'], $entry['places']);
}

it('finds the places bound to a ticket, in the order a person reads them, with zone and category', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant] = seatLocationRegistration($scene);
    $admission = seatingAdmission($registrationId, $scene['eventId'], $registrant->id);
    seatLocationBook($scene, 'A-10', $claim, $admission);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $response = $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['admissions' => [$admission->id]]))
        ->assertOk()
        ->assertJsonCount(1, 'admissions')
        ->assertJsonPath('users', [])
        ->assertJsonPath('admissions.0.subjectId', $admission->id)
        ->assertJsonPath('admissions.0.fromRegistration', false)
        ->assertJsonPath('admissions.0.places.0.id', $scene['places']['A-10'])
        ->assertJsonPath('admissions.0.places.0.planId', $scene['plan']->getKey())
        ->assertJsonPath('admissions.0.places.0.ref', 'A-10')
        ->assertJsonPath('admissions.0.places.0.zone', 'North')
        ->assertJsonPath('admissions.0.places.0.category', 'Standard');

    expect($response->json('admissions.0.places'))->toHaveCount(1);
});

it('names the places of the ticket\'s registration that no ticket is bound to when the ticket has none of its own', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant] = seatLocationRegistration($scene, 3);
    $first = seatingAdmission($registrationId, $scene['eventId'], $registrant->id);
    $second = seatingAdmission($registrationId, $scene['eventId'], null);
    seatLocationBook($scene, 'A-10', $claim, $first);
    seatLocationBook($scene, 'A-02', $claim);
    seatLocationBook($scene, 'A-01', $claim);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $response = $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['admissions' => [$first->id, $second->id]]))
        ->assertOk();

    // The ticket with a place of its own keeps to it ...
    expect($response->json('admissions.0.fromRegistration'))->toBeFalse()
        ->and(seatLocationRefs($response->json('admissions.0')))->toBe(['A-10']);
    // ... the other one is shown the registration's unbound places, said as such, A-2 before A-10.
    expect($response->json('admissions.1.fromRegistration'))->toBeTrue()
        ->and(seatLocationRefs($response->json('admissions.1')))->toBe(['A-01', 'A-02']);
});

it('answers a ticket without a place, an unknown one and another event\'s with no places and no difference', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant] = seatLocationRegistration($scene);
    $unseated = seatingAdmission((string) Str::ulid(), $scene['eventId'], $registrant->id);

    // A ticket of another event of the same brand that does hold a place there.
    $elsewhere = seatLocationScene($brand);
    ['claim' => $otherClaim, 'registrationId' => $otherRegistrationId] = seatLocationRegistration($elsewhere);
    $foreign = seatingAdmission($otherRegistrationId, $elsewhere['eventId'], null);
    seatLocationBook($elsewhere, 'A-01', $otherClaim, $foreign);

    $unknown = (string) Str::ulid();
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $response = $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['admissions' => [$unseated->id, $unknown, $foreign->id]]))
        ->assertOk();

    expect($response->json('admissions'))->toHaveCount(3);

    foreach ([0, 1, 2] as $index) {
        expect($response->json("admissions.{$index}.places"))->toBe([])
            ->and($response->json("admissions.{$index}.fromRegistration"))->toBeFalse();
    }

    expect($response->json('admissions.2.subjectId'))->toBe($foreign->id);
});

it('finds the places of people: a ticket\'s holder owns its place, the registrant the unbound ones', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $captain] = seatLocationRegistration($scene, 3);
    $mate = User::factory()->create();
    $stranger = User::factory()->create();
    $nobody = User::factory()->create();
    $captainTicket = seatingAdmission($registrationId, $scene['eventId'], $captain->id);
    $mateTicket = seatingAdmission($registrationId, $scene['eventId'], $mate->id);
    seatLocationBook($scene, 'A-01', $claim, $captainTicket);
    seatLocationBook($scene, 'A-02', $claim, $mateTicket);
    seatLocationBook($scene, 'B-01', $claim);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $response = $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['users' => [$captain->id, $mate->id, $nobody->id, $stranger->id]]))
        ->assertOk()
        ->assertJsonPath('admissions', []);

    // The captain: the place of their own ticket and the registration's unbound one — but not the mate's.
    expect(seatLocationRefs($response->json('users.0')))->toBe(['A-01', 'B-01'])
        ->and($response->json('users.0.subjectId'))->toBe($captain->id)
        // The mate holds a ticket with a place: that place is theirs and no one else's.
        ->and(seatLocationRefs($response->json('users.1')))->toBe(['A-02'])
        ->and($response->json('users.2.places'))->toBe([])
        ->and($response->json('users.3.places'))->toBe([]);
});

it('leaves out a place that left its plan', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant] = seatLocationRegistration($scene);
    $admission = seatingAdmission($registrationId, $scene['eventId'], $registrant->id);
    seatLocationBook($scene, 'A-01', $claim, $admission);
    seatingPlaces($scene['plan'])->get($scene['places']['A-01'])->delete();
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['admissions' => [$admission->id]]))
        ->assertOk()
        ->assertJsonPath('admissions.0.places', []);
});

it('answers nothing for no one asked', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId']))
        ->assertOk()
        ->assertExactJson(['admissions' => [], 'users' => []]);
});

it('refuses anything that is not a ULID, and a crowd', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);
    $crowd = array_map(fn (): string => (string) Str::ulid(), range(1, 41));

    $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['admissions' => ['not-an-id']]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['admissions.0']);
    $this->actingAs($viewer)
        ->getJson(seatLocationUrl($scene['eventId'], ['users' => $crowd]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['users']);
});

it('answers 403 without view-resources on both endpoints, whatever the event, and 404 outside the console scope', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    [$operator, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    $unknown = (string) Str::ulid();

    foreach ([
        seatLocationUrl($scene['eventId']),
        seatLocationUrl($unknown),
        "http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan-data",
        "http://admin.seating.test/admin/events/{$unknown}/seating/plan-data",
    ] as $url) {
        $this->actingAs($planner)->getJson($url)->assertForbidden();
    }

    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sl-other']);
    $user = brandConsoleUser($other, SEAT_LOCATION_VIEWER);
    resourcesConsoleSignIn($operator, $user, $other->getKey());

    $this->actingAs($user)->getJson(seatLocationUrl($scene['eventId']))->assertNotFound();
    $this->actingAs($user)
        ->getJson("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan-data")
        ->assertNotFound();
});

it('never reads another brand\'s event into the answer', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    ['claim' => $claim, 'registrationId' => $registrationId, 'registrant' => $registrant] = seatLocationRegistration($scene);
    $admission = seatingAdmission($registrationId, $scene['eventId'], $registrant->id);
    seatLocationBook($scene, 'A-01', $claim, $admission);
    [$operator] = seatingOperator(SEAT_LOCATION_VIEWER);

    // A console user of a second brand asks, with the first brand's ids, about its own event.
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sl-second']);
    $this->withBrand($other);
    $otherScene = seatLocationScene($other);
    $user = brandConsoleUser($other, SEAT_LOCATION_VIEWER);
    resourcesConsoleSignIn($operator, $user, $other->getKey());

    $this->actingAs($user)
        ->getJson(seatLocationUrl($otherScene['eventId'], ['admissions' => [$admission->id], 'users' => [$registrant->id]]))
        ->assertOk()
        ->assertJsonPath('admissions.0.places', [])
        ->assertJsonPath('users.0.places', []);
});

it('serves the plan view prop as JSON to view-resources, the same rows as the page', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    [, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);

    $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan-data")
        ->assertOk()
        ->assertJsonPath('eventId', $scene['eventId'])
        ->assertJsonCount(1, 'plans')
        ->assertJsonPath('plans.0.name', 'Hall A')
        ->assertJsonPath('categories.0.name', 'Standard')
        ->assertJsonPath('selectedPlanId', $scene['plan']->getKey())
        ->assertJsonPath('canManagePresets', false);
});

it('tells the slot whether to draw anything: view-resources and a published plan', function (): void {
    $brand = $this->withBrand();
    $scene = seatLocationScene($brand);
    $quiet = seatingEventWindow($brand, 'Quiet event');
    Plan::factory()->create(['event_id' => $quiet]);
    [$operator, $viewer] = seatingOperator(SEAT_LOCATION_VIEWER);
    $slot = fn (string $eventId): array => app(BuildSeatLocatorSlot::class)->handle(['eventId' => $eventId, 'brandId' => $brand->getKey()], 'admission', 'admission-desk');

    resourcesConsoleSignIn($operator, $viewer);
    expect($slot($scene['eventId']))->toBe(['eventId' => $scene['eventId'], 'kind' => 'admission', 'surface' => 'admission-desk', 'available' => true])
        ->and($slot($quiet)['available'])->toBeFalse()
        ->and($slot('')['available'])->toBeFalse();

    // A desk account that may check people in but not look at the hall.
    $desk = seatingOperatorUser($operator, ['platform.access-admin']);
    resourcesConsoleSignIn($operator, $desk);
    expect($slot($scene['eventId'])['available'])->toBeFalse();

    resourcesConsoleSignIn($operator, User::factory()->create(), resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery(SeatLocationQuery::class))->toBeFalse();
});
