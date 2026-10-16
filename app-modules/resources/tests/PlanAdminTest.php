<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceEventVenue;
use Konventix\Resources\Models\ResourceType;

/**
 * Design §8.2 / §11 (`PlanAdminTest`, part 1): the plan console on the
 * operator host — index, create, publish, export, import, occupancy and
 * operator reservations, plus the capability gate. Edit, update and
 * validate are S7's half of this file.
 *
 * Every brand-owned row is created before the admin-host request: that
 * request resolves no brand, and a factory row created after it has
 * nothing to be stamped with (.ai/rules/tests.md).
 *
 * Places come from `seatingPlaceRow($plan, $type, $ref, $attributes)` in
 * `app-modules/resources/tests/Helpers.php` (Task 25). It is not
 * redeclared here: helper names are process-global, so a second
 * declaration would be a fatal `Cannot redeclare` for every worker
 * (.ai/rules/tests.md).
 */
it('403s the plan console without the manage-plans capability', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.manage-resource-types']);

    $this->actingAs($admin)
        ->get('http://admin.seating.test/admin/plans')
        ->assertForbidden();
});

it('lists plans with event name, place count, version and publication', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand, 'SXLan 2027');
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A', 'version' => 3]);
    seatingPlaceRow($plan, $type, 'A-01');
    seatingPlaceRow($plan, $type, 'A-02');
    Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall B']);

    $this->actingAs($admin)
        ->get('http://admin.seating.test/admin/plans')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/plans/Index')
            ->has('plans.data', 2)
            ->where('plans.data.0.name', 'Hall A')
            ->where('plans.data.0.eventName', 'SXLan 2027')
            ->where('plans.data.0.places', 2)
            ->where('plans.data.0.version', 3)
            ->where('plans.data.0.publishedAt', null)
            ->where('plans.data.1.places', 0)
            ->has('events', 1));
});

it('creates an empty plan at version 0 under the chosen brand', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans', [
            'brand_id' => $brand->getKey(),
            'eventId' => $eventId,
            'name' => 'Hall A',
            'floorLabel' => 'Ground floor',
            'widthMm' => 40000,
            'heightMm' => 25000,
            'unitDisplay' => 'cm',
            'snapStep' => 100,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $plan = Plan::withoutBrandScope()->where('name', 'Hall A')->sole();

    expect($plan->brand_id)->toBe($brand->getKey())
        ->and($plan->event_id)->toBe($eventId)
        ->and($plan->version)->toBe(0)
        ->and($plan->published_at)->toBeNull()
        ->and($plan->width_mm)->toBe(40000)
        // The brief's own draft read `elements` as a Collection
        // (`->elements->count()`); `PlanDocumentData::$elements` is a plain
        // `list<PlanElementData>` array (see PlanGeometry's `foreach
        // ($document->elements as $element)`), so `->count()` on it is a
        // fatal `Call to a member function count() on array` — count() the
        // array itself instead.
        ->and(count($plan->document->elements))->toBe(0)
        ->and($plan->created_by)->toBe($admin->getKey());
});

it('refuses a second plan with the same name for the event', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A']);

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans', [
            'brand_id' => $brand->getKey(),
            'eventId' => $eventId,
            'name' => 'Hall A',
            'floorLabel' => null,
            'widthMm' => 40000,
            'heightMm' => 25000,
            'unitDisplay' => 'cm',
            'snapStep' => 100,
        ])
        ->assertSessionHasErrors('name');

    expect(Plan::withoutBrandScope()->where('name', 'Hall A')->count())->toBe(1);
});

it('publishes and unpublishes a plan, flipping is_published on its places', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    seatingPlaceRow($plan, $type, 'A-01');

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/'.$plan->getKey().'/publish')
        ->assertRedirect();

    expect($plan->refresh()->published_at)->not->toBeNull()
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->getKey())->where('is_published', true)->count())->toBe(1);

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/'.$plan->getKey().'/unpublish')
        ->assertRedirect();

    expect($plan->refresh()->published_at)->toBeNull()
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->getKey())->where('is_published', true)->count())->toBe(0);
});

it('exports the canonical document as a JSON download', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $plan = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A']);
    $expected = app(ExportPlan::class)->handle($plan);

    $response = $this->actingAs($admin)
        ->get('http://admin.seating.test/admin/plans/'.$plan->getKey().'/export')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertDownload('hall-a.json');

    expect($response->streamedContent())->toBe($expected);
});

it('imports an uploaded document into a new plan', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $document = seatingPlanDocument($type->getKey(), places: 3);

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/upload', [
            'brand_id' => $brand->getKey(),
            'eventId' => $eventId,
            'name' => 'Imported hall',
            'file' => UploadedFile::fake()->createWithContent('hall.json', (string) json_encode($document)),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $plan = Plan::withoutBrandScope()->where('name', 'Imported hall')->sole();

    expect($plan->brand_id)->toBe($brand->getKey())
        ->and($plan->version)->toBe(1)
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->getKey())->count())->toBe(3)
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->getKey())->pluck('ref')->sort()->values()->all())
        ->toBe(['A-01', 'A-02', 'A-03']);
});

it('refuses an upload that is not a JSON document', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/upload', [
            'brand_id' => $brand->getKey(),
            'eventId' => $eventId,
            'name' => 'Broken',
            'file' => UploadedFile::fake()->createWithContent('hall.json', '{not json'),
        ])
        ->assertSessionHasErrors('file');

    expect(Plan::withoutBrandScope()->where('name', 'Broken')->exists())->toBeFalse();
});

it('answers occupancy per place from the bookings', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $booked = seatingPlaceRow($plan, $type, 'A-01');
    $held = seatingPlaceRow($plan, $type, 'A-02');
    $blocked = seatingPlaceRow($plan, $type, 'A-03', ['blocked' => true]);
    $free = seatingPlaceRow($plan, $type, 'A-04');

    $registrationId = (string) Str::ulid();
    $confirmed = ResourceBooking::factory()->create([
        'resource_id' => $booked->getKey(),
        'registration_id' => $registrationId,
        'holder_id' => $registrationId,
        'state' => BookingState::Confirmed,
    ]);
    ResourceBooking::factory()->create([
        'resource_id' => $held->getKey(),
        'state' => BookingState::Held,
        'hold_expires_at' => now()->addMinutes(30),
    ]);
    // History does not occupy: a released booking must read as free.
    ResourceBooking::factory()->create([
        'resource_id' => $free->getKey(),
        'state' => BookingState::Released,
    ]);

    $this->actingAs($admin)
        ->getJson('http://admin.seating.test/admin/plans/'.$plan->getKey().'/occupancy')
        ->assertOk()
        ->assertJsonPath('places.'.$booked->getKey().'.state', 'booked')
        ->assertJsonPath('places.'.$booked->getKey().'.holderType', 'registration')
        ->assertJsonPath('places.'.$booked->getKey().'.registrationId', $registrationId)
        ->assertJsonPath('places.'.$booked->getKey().'.bookingId', $confirmed->getKey())
        ->assertJsonPath('places.'.$held->getKey().'.state', 'held')
        ->assertJsonPath('places.'.$blocked->getKey().'.state', 'unavailable')
        ->assertJsonPath('places.'.$free->getKey().'.state', 'free')
        ->assertJsonPath('places.'.$free->getKey().'.bookingId', null);
});

it('names the occupant and links the registration in the occupancy', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator([
        'platform.access-admin',
        'resources.manage-resource-types',
        'resources.manage-plans',
        'resources.book-on-behalf',
        'registration.view-registrations',
    ]);

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $window = seatingWindow($eventId, $brand->getKey());
    $registrantPlace = seatingPlaceRow($plan, $type, 'B-01');
    $ticketPlace = seatingPlaceRow($plan, $type, 'B-02');
    $outsidePlace = seatingPlaceRow($plan, $type, 'B-03');
    $reservedPlace = seatingPlaceRow($plan, $type, 'B-04');

    $registrant = User::factory()->create(['name' => 'Berta Beispiel']);
    $holder = User::factory()->create(['name' => 'Hans Halter']);
    $stranger = User::factory()->create(['name' => 'Fremde Person']);
    foreach ([$registrant, $holder] as $member) {
        BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);
    }

    $first = (string) Str::ulid();
    $claimOne = seatingClaim($eventId, $first, $registrant->id, [$type->id]);
    seatingBooking($registrantPlace, $window, $first, $claimOne);

    $second = (string) Str::ulid();
    $claimTwo = seatingClaim($eventId, $second, $registrant->id, [$type->id]);
    $admission = seatingAdmission($second, $eventId, $holder->id);
    $two = seatingBooking($ticketPlace, $window, $second, $claimTwo);
    $two->forceFill(['admission_id' => $admission->getKey()])->save();

    $third = (string) Str::ulid();
    $claimThree = seatingClaim($eventId, $third, $stranger->id, [$type->id]);
    seatingBooking($outsidePlace, $window, $third, $claimThree);

    ResourceBooking::factory()->create([
        'resource_id' => $reservedPlace->getKey(),
        'holder_type' => ResourceBooking::HOLDER_OPERATOR,
        'registration_id' => null,
        'state' => BookingState::Confirmed,
    ]);

    $this->actingAs($admin)
        ->getJson('http://admin.seating.test/admin/plans/'.$plan->getKey().'/occupancy')
        ->assertOk()
        ->assertJsonPath('places.'.$registrantPlace->getKey().'.holderName', 'Berta Beispiel')
        ->assertJsonPath('places.'.$registrantPlace->getKey().'.registrationUrl', route('admin.registrations.show', $first))
        ->assertJsonPath('places.'.$ticketPlace->getKey().'.holderName', 'Hans Halter')
        ->assertJsonPath('places.'.$ticketPlace->getKey().'.registrationUrl', route('admin.registrations.show', $second))
        ->assertJsonPath('places.'.$outsidePlace->getKey().'.holderName', null)
        ->assertJsonPath('places.'.$outsidePlace->getKey().'.registrationUrl', route('admin.registrations.show', $third))
        ->assertJsonPath('places.'.$reservedPlace->getKey().'.holderName', null)
        ->assertJsonPath('places.'.$reservedPlace->getKey().'.registrationUrl', null);
});

it('links the registration only for viewers who may open it', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $window = seatingWindow($eventId, $brand->getKey());
    $place = seatingPlaceRow($plan, $type, 'B-01');
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id]);
    seatingBooking($place, $window, $registrationId, $claim);

    $this->actingAs($admin)
        ->getJson('http://admin.seating.test/admin/plans/'.$plan->getKey().'/occupancy')
        ->assertOk()
        ->assertJsonPath('places.'.$place->getKey().'.registrationId', $registrationId)
        ->assertJsonPath('places.'.$place->getKey().'.registrationUrl', null);
});

it('reserves a place for the operator and refuses the same place twice', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $place = seatingPlaceRow($plan, $type, 'A-01');

    $url = 'http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$place->getKey().'/reserve';

    $this->actingAs($admin)->post($url)->assertSessionHasNoErrors()->assertRedirect();

    $booking = ResourceBooking::withoutBrandScope()->where('resource_id', $place->getKey())->sole();

    expect($booking->holder_type)->toBe(ResourceBooking::HOLDER_OPERATOR)
        ->and($booking->holder_id)->toBe($admin->getKey())
        ->and($booking->state)->toBe(BookingState::Confirmed);

    // The second hold dies on the exclusion constraint inside the Action's
    // own DB::transaction (a savepoint under RefreshDatabase), so the
    // connection is still usable for the assertion after the 422
    // (.ai/rules/tests.md, design §10).
    $this->actingAs($admin)->post($url)->assertSessionHasErrors('place');

    expect(ResourceBooking::withoutBrandScope()->where('resource_id', $place->getKey())->count())->toBe(1);
});

it('releases an operator reservation', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $place = seatingPlaceRow($plan, $type, 'A-01');

    $url = 'http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$place->getKey().'/reserve';

    $this->actingAs($admin)->post($url)->assertRedirect();
    $this->actingAs($admin)->delete($url)->assertSessionHasNoErrors()->assertRedirect();

    expect(ResourceBooking::withoutBrandScope()->where('resource_id', $place->getKey())->sole()->state)
        ->toBe(BookingState::Released);

    // Nothing left to release: a field error, not a 500.
    $this->actingAs($admin)->delete($url)->assertSessionHasErrors('place');
});

it('needs book-on-behalf for reservations, not manage-plans', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $place = seatingPlaceRow($plan, $type, 'A-01');

    $this->actingAs($admin)
        ->post('http://admin.seating.test/admin/plans/'.$plan->getKey().'/places/'.$place->getKey().'/reserve')
        ->assertForbidden();
});

it('renders the plan index page', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    [, $admin] = seatingOperator();

    Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A']);

    $this->actingAs($admin)
        ->get('http://admin.seating.test/admin/plans')
        ->assertOk()
        ->assertSee('Hall A');
});

/*
 * Part 2 — the editor surface (design §8.3): the edit page, the JSON save
 * with its three answers (200 result, 409 stale, 422 conflicts), the dry
 * run, and the capability gate on all three.
 */

it('renders the editor with categories and occupancy on the admin host', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds] = seatingEditorPlan($brand, $eventId, $category);

    $booking = ResourceBooking::factory()->create([
        'resource_id' => $placeIds[0],
        'holder_type' => ResourceBooking::HOLDER_OPERATOR,
        'holder_id' => $admin->getKey(),
        'state' => BookingState::Confirmed,
    ]);

    $this->actingAs($admin)
        ->get("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/plans/Edit')
            ->where('editor.plan.id', $plan->getKey())
            ->where('editor.version', $plan->version)
            ->where('editor.snapStep', $plan->snap_step)
            ->where('editor.canReserve', true)
            ->has('editor.categories', 1)
            ->where('editor.categories.0.id', $category->getKey())
            ->has('editor.plan.document.elements', 3)
            ->where("editor.occupancy.places.{$placeIds[0]}.holderType", 'operator')
            ->where("editor.occupancy.places.{$placeIds[0]}.bookingId", $booking->getKey())
            ->where("editor.occupancy.places.{$placeIds[1]}.state", 'free')
            ->where("editor.occupancy.places.{$placeIds[1]}.holderType", null));
});

it('saves a moved and an added place and answers the new version', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category);

    $newId = (string) Str::ulid();
    $document = seatingEditorDocument($groupId, [...$placeIds, $newId], $category->getKey())->toArray();
    $document['elements'][1]['x'] = 5000;

    $this->actingAs($admin)
        ->putJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}", [
            'expectedVersion' => $plan->version,
            'document' => $document,
            'resolutions' => [],
        ])
        ->assertOk()
        ->assertJsonPath('version', $plan->version + 1);

    expect(Resource::withoutBrandScope()->whereKey($newId)->exists())->toBeTrue()
        ->and($plan->refresh()->version)->toBe($plan->version)
        ->and($plan->document->elements[1]->x)->toBe(5000);
});

it('answers 409 with the current version when the expected version is stale', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category);

    $this->actingAs($admin)
        ->putJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}", [
            'expectedVersion' => $plan->version - 1,
            'document' => seatingEditorDocument($groupId, $placeIds, $category->getKey())->toArray(),
            'resolutions' => [],
        ])
        ->assertStatus(409)
        ->assertExactJson(['currentVersion' => $plan->version]);

    expect(Plan::withoutBrandScope()->whereKey($plan->getKey())->value('version'))->toBe($plan->version);
});

it('answers 422 with the conflict list when an occupied place is removed, and releases it on resend', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category);

    $booking = ResourceBooking::factory()->create([
        'resource_id' => $placeIds[0],
        'holder_type' => ResourceBooking::HOLDER_OPERATOR,
        'holder_id' => $admin->getKey(),
        'state' => BookingState::Confirmed,
    ]);

    $withoutFirst = seatingEditorDocument($groupId, [$placeIds[1]], $category->getKey())->toArray();

    $this->actingAs($admin)
        ->putJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}", [
            'expectedVersion' => $plan->version,
            'document' => $withoutFirst,
            'resolutions' => [],
        ])
        ->assertStatus(422)
        ->assertJsonPath('conflicts.0.placeId', $placeIds[0])
        ->assertJsonPath('conflicts.0.reason', 'deleted')
        ->assertJsonPath('conflicts.0.bookings.0.bookingId', $booking->getKey())
        // useHttp reads only `errors` on a 422 — the list is mirrored there.
        ->assertJsonPath('errors.conflicts.0.placeId', $placeIds[0]);

    expect(Resource::withoutBrandScope()->whereKey($placeIds[0])->exists())->toBeTrue()
        ->and($plan->refresh()->version)->toBe($plan->version);

    Event::fake([ResourceBookingReleased::class]);

    $this->actingAs($admin)
        ->putJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}", [
            'expectedVersion' => $plan->version,
            'document' => $withoutFirst,
            'resolutions' => [['placeId' => $placeIds[0], 'resolution' => 'release']],
        ])
        ->assertOk()
        ->assertJsonPath('version', $plan->version + 1);

    Event::assertDispatched(ResourceBookingReleased::class);

    expect($booking->refresh()->state)->toBe(BookingState::Released)
        ->and(Resource::withoutBrandScope()->withTrashed()->whereKey($placeIds[0])->first()?->trashed())->toBeTrue();
});

it('validates without writing and returns the same conflict list', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category);

    $booking = ResourceBooking::factory()->create([
        'resource_id' => $placeIds[0],
        'holder_type' => ResourceBooking::HOLDER_OPERATOR,
        'holder_id' => $admin->getKey(),
        'state' => BookingState::Confirmed,
    ]);

    $this->actingAs($admin)
        ->postJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/validate", [
            'expectedVersion' => $plan->version,
            'document' => seatingEditorDocument($groupId, [$placeIds[1]], $category->getKey())->toArray(),
            'resolutions' => [],
        ])
        ->assertOk()
        ->assertJsonPath('conflicts.0.placeId', $placeIds[0])
        ->assertJsonPath('conflicts.0.reason', 'deleted')
        ->assertJsonStructure(['conflicts', 'warnings']);

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($plan->refresh()->version)->toBe($plan->version)
        ->and(Resource::withoutBrandScope()->whereKey($placeIds[0])->exists())->toBeTrue();
});

it('403s the editor, the save and the dry run without manage-plans', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(['platform.access-admin']);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category);

    $payload = [
        'expectedVersion' => $plan->version,
        'document' => seatingEditorDocument($groupId, $placeIds, $category->getKey())->toArray(),
        'resolutions' => [],
    ];

    $this->actingAs($admin)
        ->get("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/edit")
        ->assertForbidden();

    $this->actingAs($admin)
        ->putJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}", $payload)
        ->assertForbidden();

    $this->actingAs($admin)
        ->postJson("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/validate", $payload)
        ->assertForbidden();
});

it('shows a brand user only their brand\'s plans, and names their brand on a category', function (): void {
    // #163: plans stop at the brand user's own brand, and the category
    // editor names that brand from the console scope.
    [$operator] = seatingOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-a', 'name' => 'Brand A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-b', 'name' => 'Brand B']);
    $eventA = seatingEventWindow($a, 'Event A');
    $eventB = seatingEventWindow($b, 'Event B');
    Plan::factory()->create(['brand_id' => $a->getKey(), 'event_id' => $eventA, 'name' => 'Mine']);
    Plan::factory()->create(['brand_id' => $b->getKey(), 'event_id' => $eventB, 'name' => 'Theirs']);
    $type = ResourceType::factory()->forEvent($eventA)->create(['brand_id' => $a->getKey()]);
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans', 'resources.manage-resource-types']);

    $this->actingAs($user)
        ->get('http://admin.seating.test/admin/plans')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Mine']));

    $this->actingAs($user)
        ->get('http://admin.seating.test/admin/resource-types/'.$type->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('type.brandName', 'Brand A'));
});

it('refuses a brand user creating categories or plans under a sibling brand', function (): void {
    [$operator] = seatingOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-b']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-resource-types', 'resources.manage-plans']);

    $this->actingAs($user)
        ->from('http://admin.seating.test/admin/resource-types')
        ->post('http://admin.seating.test/admin/resource-types', ['brand_id' => $b->getKey(), 'name' => 'Leak'])
        ->assertSessionHasErrors('brand_id');

    $this->actingAs($user)
        ->from('http://admin.seating.test/admin/plans')
        ->post('http://admin.seating.test/admin/plans', ['brand_id' => $b->getKey(), 'name' => 'Leak'])
        ->assertSessionHasErrors('brand_id');

    $this->actingAs($user)
        ->from('http://admin.seating.test/admin/plans')
        ->post('http://admin.seating.test/admin/plans/upload', [
            'brand_id' => $b->getKey(),
            'eventId' => (string) Str::ulid(),
            'name' => 'Leak',
            'file' => UploadedFile::fake()->createWithContent('plan.json', '{}'),
        ])
        ->assertSessionHasErrors('brand_id');
});

it('keeps the plan console to the console scope of the admin host operator (#451)', function (): void {
    [$operator, $admin] = seatingOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sc-mine']);
    $other = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'sc-other']);
    $mineEvent = seatingEventWindow($mine, 'Mine Event');
    $otherEvent = seatingEventWindow($other, 'Other Event');
    $mineVenue = (string) Str::ulid();
    $otherVenue = (string) Str::ulid();
    foreach ([[$mine, $mineEvent, $mineVenue], [$other, $otherEvent, $otherVenue]] as [$brand, $event, $venue]) {
        (new ResourceEventVenue([
            'event_id' => $event, 'venue_id' => $venue,
            'name' => 'Hall '.$brand->slug, 'city' => null, 'is_primary' => true,
        ]))->forceFill(['brand_id' => $brand->getKey()])->save();
    }
    $minePlan = Plan::factory()->create(['brand_id' => $mine->getKey(), 'event_id' => $mineEvent, 'name' => 'Mine']);
    $otherPlan = Plan::factory()->create(['brand_id' => $other->getKey(), 'event_id' => $otherEvent, 'name' => 'Theirs']);
    $host = 'http://admin.seating.test/admin/plans';

    $this->actingAs($admin)->get($host.'?brand='.$other->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('plans.data', 0)
            ->where('events', fn ($events) => collect($events)->pluck('id')->all() === [$mineEvent]
                && collect($events[0]['venues'])->pluck('id')->all() === [$mineVenue]));

    $this->actingAs($admin)->get($host)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Mine']));

    $this->actingAs($admin)->get("{$host}/{$minePlan->getKey()}/edit")->assertOk();
    $this->actingAs($admin)->get("{$host}/{$otherPlan->getKey()}/edit")->assertNotFound();
    $this->actingAs($admin)->get("{$host}/{$otherPlan->getKey()}/export")->assertNotFound();
    $this->actingAs($admin)->put("{$host}/{$otherPlan->getKey()}/venue", ['venueId' => $otherVenue])->assertNotFound();
    $this->actingAs($admin)->post("{$host}/{$otherPlan->getKey()}/publish")->assertNotFound();
});

/** Prefixed helper: Pest helpers are process-global (.ai/rules/tests.md). */
function seatingSelectionPlan(string $name, string $eventId): Plan
{
    return Plan::factory()->create(['event_id' => $eventId, 'name' => $name]);
}

it('defaults the plans list to the console selection and lets it deviate (#379)', function (): void {
    [$operator, $admin] = seatingOperator();
    $sx31 = $this->withBrand(Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sx31-379', 'name' => 'SX31']));
    $sxEvent = seatingEventWindow($sx31, 'SX31 2027');
    $sxNext = seatingEventWindow($sx31, 'SX31 2028');
    seatingSelectionPlan('SX31 Main', $sxEvent);
    seatingSelectionPlan('SX31 Next', $sxNext);
    $other = $this->withBrand(Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other-379', 'name' => 'Other']));
    $otherEvent = seatingEventWindow($other, 'Other 2027');
    seatingSelectionPlan('Other Main', $otherEvent);
    $url = 'http://admin.seating.test/admin/plans';
    $names = fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all();

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', $sx31->getKey())
            ->where('plans.data', fn ($rows) => $names($rows) === ['SX31 Main', 'SX31 Next']));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', null)
            ->where('plans.data', fn ($rows) => $names($rows) === ['Other Main', 'SX31 Main', 'SX31 Next']));
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.data', fn ($rows) => $names($rows) === ['Other Main']));

    $this->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => $sxNext]);
    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', $sxNext)
            ->where('plans.data', fn ($rows) => $names($rows) === ['SX31 Next']));
    $this->get($url.'?event=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', null)
            ->where('plans.data', fn ($rows) => $names($rows) === ['SX31 Main', 'SX31 Next']));
    $this->get($url.'?event='.$sxEvent)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.data', fn ($rows) => $names($rows) === ['SX31 Main']));
});
