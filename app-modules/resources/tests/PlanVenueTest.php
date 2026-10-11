<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Event\Events\EventVenuesReplayed;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\ChangePlanVenue;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceEventVenue;
use Konventix\Resources\Models\ResourceType;

/**
 * #378: a plan's venue is one of its event's venues, read from Resources'
 * own projection (ADR-0004).
 */
function seatingPlanData(string $eventId, string $name = 'Hall A', ?string $venueId = null): PlanData
{
    return new PlanData(eventId: $eventId, name: $name, floorLabel: null, widthMm: 40000, heightMm: 25000, venueId: $venueId);
}

it('projects the venues of an event and moves the primary flag', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $first = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $second = seatingVenue($brand, $eventId, 'Aula');

    expect(ResourceEventVenue::forEvent($brand->getKey(), $eventId)->pluck('venue_id')->all())->toBe([$first, $second]);

    seatingVenue($brand, $eventId, 'Aula', primary: true, venueId: $second);

    expect(ResourceEventVenue::forEvent($brand->getKey(), $eventId)->pluck('venue_id')->all())->toBe([$second, $first])
        ->and(ResourceEventVenue::withoutBrandScope()->where('event_id', $eventId)->where('is_primary', true)->count())->toBe(1);

    event(new VenueUpdated(venueId: $first, brandId: $brand->getKey(), name: 'Mensa Neu', city: 'Stralsund', countryCode: 'DE'));
    event(new VenueUnassigned(eventId: $eventId, venueId: $second, brandId: $brand->getKey()));

    $rows = ResourceEventVenue::withoutBrandScope()->where('event_id', $eventId)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->name)->toBe('Mensa Neu');
});

it('drops venues of the event a replay did not re-emit and leaves other events alone (#452)', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $otherEventId = seatingEventWindow($brand, 'Other');
    $kept = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $stale = seatingVenue($brand, $eventId, 'Aula');
    $other = seatingVenue($brand, $otherEventId, 'Foyer', primary: true);

    event(new EventVenuesReplayed(eventId: $eventId, brandId: $brand->getKey(), venueIds: [$kept]));

    expect(ResourceEventVenue::withoutBrandScope()->where('event_id', $eventId)->pluck('venue_id')->all())->toBe([$kept])
        ->and(ResourceEventVenue::withoutBrandScope()->where('event_id', $otherEventId)->pluck('venue_id')->all())->toBe([$other])
        ->and(ResourceEventVenue::withoutBrandScope()->where('venue_id', $stale)->exists())->toBeFalse();

    event(new EventVenuesReplayed(eventId: $eventId, brandId: $brand->getKey(), venueIds: []));

    expect(ResourceEventVenue::withoutBrandScope()->where('event_id', $eventId)->count())->toBe(0);
});

it('creates a plan on the chosen venue of the event', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $aula = seatingVenue($brand, $eventId, 'Aula');

    $plan = app(CreatePlan::class)->handle($brand->getKey(), seatingPlanData($eventId, venueId: $aula), null);

    expect($plan->fresh()->venue_id)->toBe($aula);
});

it('defaults a new plan to the primary venue of the event', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $mensa = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    seatingVenue($brand, $eventId, 'Aula');

    $plan = app(CreatePlan::class)->handle($brand->getKey(), seatingPlanData($eventId), null);

    expect($plan->fresh()->venue_id)->toBe($mensa);
});

it('leaves the venue empty for an event without venues', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);

    $plan = app(CreatePlan::class)->handle($brand->getKey(), seatingPlanData($eventId), null);

    expect($plan->fresh()->venue_id)->toBeNull();
});

it('refuses a venue that does not belong to the event on create and on change', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $otherEvent = seatingEventWindow($brand, 'Other');
    seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $foreign = seatingVenue($brand, $otherEvent, 'Elsewhere', primary: true);

    $errors = seatingRefusal(fn () => app(CreatePlan::class)->handle($brand->getKey(), seatingPlanData($eventId, venueId: $foreign), null));

    expect($errors)->toHaveKey('venueId')
        ->and(Plan::withoutBrandScope()->where('event_id', $eventId)->count())->toBe(0);

    $plan = Plan::factory()->create(['event_id' => $eventId]);
    $errors = seatingRefusal(fn () => app(ChangePlanVenue::class)->handle($plan, $foreign));

    expect($errors)->toHaveKey('venueId')
        ->and($plan->fresh()->venue_id)->toBeNull();
});

it('carries a changed venue onto the places, including removed ones', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $mensa = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $aula = seatingVenue($brand, $eventId, 'Aula');
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = Plan::factory()->create(['event_id' => $eventId, 'venue_id' => $mensa]);
    $a = seatingPlaceRow($plan, $type, 'A-01', ['venue_id' => $mensa]);
    $b = seatingPlaceRow($plan, $type, 'A-02', ['venue_id' => $mensa]);
    $b->delete();

    app(ChangePlanVenue::class)->handle($plan, $aula);

    expect($plan->fresh()->venue_id)->toBe($aula)
        ->and($a->fresh()->venue_id)->toBe($aula)
        ->and(Resource::withoutBrandScope()->withTrashed()->find($b->id)->venue_id)->toBe($aula);
});

it('changes the venue through the console route', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $mensa = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $aula = seatingVenue($brand, $eventId, 'Aula');
    $plan = Plan::factory()->create(['event_id' => $eventId, 'venue_id' => $mensa]);
    [, $admin] = seatingOperator();

    $this->actingAs($admin)
        ->put("http://admin.seating.test/admin/plans/{$plan->id}/venue", ['venueId' => $aula])
        ->assertSessionHasNoErrors();

    expect($plan->fresh()->venue_id)->toBe($aula);

    $this->actingAs($admin)
        ->put("http://admin.seating.test/admin/plans/{$plan->id}/venue", ['venueId' => (string) Str::ulid()])
        ->assertSessionHasErrors('venueId');

    expect($plan->fresh()->venue_id)->toBe($aula);
});

/**
 * One import per test: the example document's element ids are the place
 * ids, so a second import of it in one database would collide.
 */
function seatingImportVenue(object $test, Brand $brand, ?string $venueOption, bool $expectSuccess = true): array
{
    $eventId = seatingEvent($brand);
    seatingCategory($eventId, 'seat');
    $mensa = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $aula = seatingVenue($brand, $eventId, 'Aula');

    $options = [
        'file' => 'app-modules/resources/database/seeders/plans/example-160.json',
        '--event' => $eventId, '--name' => 'Hall', '--brand' => $brand->slug, '--category' => 'seat',
    ];

    if ($venueOption !== null) {
        $options['--venue'] = $venueOption;
    }

    expect($test->artisan('resources:plan-import', $options)->run())->toBe($expectSuccess ? 0 : 1);

    return [Plan::withoutBrandScope()->where('event_id', $eventId)->first(), $mensa, $aula];
}

it('imports onto the primary venue by default', function (): void {
    [$plan, $mensa] = seatingImportVenue($this, $this->withBrand(), null);

    expect($plan->venue_id)->toBe($mensa);
});

it('imports onto the venue given by --venue and carries it onto the places', function (): void {
    [$plan, , $aula] = seatingImportVenue($this, $this->withBrand(), 'aula');

    expect($plan->venue_id)->toBe($aula)
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->id)->where('venue_id', '!=', $aula)->exists())->toBeFalse()
        ->and(Resource::withoutBrandScope()->where('plan_id', $plan->id)->count())->toBe(160);
});

it('refuses --venue naming no venue of the event and creates no plan', function (): void {
    [$plan] = seatingImportVenue($this, $this->withBrand(), 'Nowhere', expectSuccess: false);

    expect($plan)->toBeNull();
});

it('a save after a venue change copies the new venue onto new places', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $mensa = seatingVenue($brand, $eventId, 'Mensa', primary: true);
    $aula = seatingVenue($brand, $eventId, 'Aula');
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);
    $plan->forceFill(['venue_id' => $mensa])->save();

    $a = seatingPlace($type->id, 'A-01');
    seatingSave($plan, seatingDocument([$a]));
    app(ChangePlanVenue::class)->handle($plan->fresh(), $aula);

    $b = seatingPlace($type->id, 'A-02', ['x' => 800]);
    seatingSave($plan->fresh(), seatingDocument([$a, $b]));

    expect(seatingPlaces($plan)->pluck('venue_id')->unique()->all())->toBe([$aula]);
});

it('refuses --venue by name when two venues of the event share it', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    seatingCategory($eventId, 'seat');
    seatingVenue($brand, $eventId, 'Halle', primary: true);
    seatingVenue($brand, $eventId, 'Halle');

    $exit = $this->artisan('resources:plan-import', [
        'file' => 'app-modules/resources/database/seeders/plans/example-160.json',
        '--event' => $eventId, '--name' => 'Hall', '--brand' => $brand->slug, '--category' => 'seat', '--venue' => 'halle',
    ])->run();

    expect($exit)->toBe(1)
        ->and(Plan::withoutBrandScope()->where('event_id', $eventId)->exists())->toBeFalse();
});
