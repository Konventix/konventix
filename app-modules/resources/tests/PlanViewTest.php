<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\PlansViewQuery;

/**
 * F3b (D-RES-04): the organiser's plan view — a read-only page of an event's
 * published plans for `view-resources`, not only `manage-plans`: the page,
 * its beamer variant, the live occupancy, the event chooser and the
 * navigation entry. Saved views are PlanViewPresetTest. Admin-host requests
 * resolve no brand, so every row is created before the request
 * (.ai/rules/tests.md). Helpers are prefixed `planView`.
 */
const PLAN_VIEW_VIEWER = ['platform.access-admin', 'resources.view-resources'];

/**
 * An event with a published plan "Hall A" (two places, a stage station facing
 * down and an inactive one), a draft "Hall B", and one booked place.
 *
 * @return array{eventId: string, plan: Plan, draft: Plan, booked: string, registrationId: string, type: ResourceType}
 */
function planViewScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand, 'SXLan 2027');
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $plan = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A', 'floor_label' => 'Ground floor']);
    seatingSave($plan, seatingDocument([
        seatingPlace($type->id, 'A-01', ['x' => 1000, 'y' => 3000]),
        seatingPlace($type->id, 'A-02', ['x' => 2000, 'y' => 3000]),
        seatingStation('Stage', ['stationType' => 'infopoint', 'rotation' => 180, 'x' => 4000, 'y' => 1000]),
        seatingStation('Old desk', ['stationType' => 'checkin', 'active' => false]),
    ]));
    app(PublishPlan::class)->handle($plan);
    $first = seatingPlaces($plan)->firstWhere('ref', 'A-01');

    $draft = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall B']);

    $registrant = User::factory()->create(['name' => 'Berta Beispiel']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $registrant->getKey()]);
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, $registrant->id, [$type->id]);
    seatingBooking($first, seatingWindow($eventId, $brand->getKey()), $registrationId, $claim);

    return ['eventId' => $eventId, 'plan' => $plan, 'draft' => $draft, 'booked' => $first->getKey(), 'registrationId' => $registrationId, 'type' => $type];
}

it('shows the organiser view to a holder of view-resources without manage-plans', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/PlanView')
            ->where('view.eventId', $scene['eventId'])
            ->where('view.eventName', 'SXLan 2027')
            ->has('view.plans', 1)
            ->where('view.plans.0.name', 'Hall A')
            ->where('view.plans.0.floorLabel', 'Ground floor')
            ->has('view.categories', 1)
            ->where('view.categories.0.name', 'Standard')
            ->where('view.selectedPlanId', $scene['plan']->getKey())
            ->where('view.canManagePresets', false)
            ->has('view.presets', 0)
            ->where('view.occupancy.places.'.$scene['booked'].'.state', 'booked')
            ->where('view.occupancy.places.'.$scene['booked'].'.holderName', 'Berta Beispiel'));
});

it('offers the stations on offer as viewpoints, with the world heading', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('view.stations', 1)
            ->where('view.stations.0.name', 'Stage')
            ->where('view.stations.0.type', 'infopoint')
            ->where('view.stations.0.headingDegrees', 180)
            ->where('view.stations.0.xMm', 4000)
            ->where('view.stations.0.yMm', 1000)
            ->where('view.stations.0.active', true)
            ->where('view.stations.0.planId', $scene['plan']->getKey()));
});

it('lists only published plans and opens on the plan the URL names', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    $second = Plan::factory()->published()->create(['event_id' => $scene['eventId'], 'name' => 'Hall C']);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan?plan={$second->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('view.plans', 2)
            ->where('view.plans.0.name', 'Hall A')
            ->where('view.plans.1.name', 'Hall C')
            ->where('view.selectedPlanId', $second->getKey())
            ->where('view.occupancy.places', []));

    // A plan that is not the event's published one falls back to the first.
    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan?plan={$scene['draft']->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('view.selectedPlanId', $scene['plan']->getKey()));
});

it('renders an event without a published plan as an empty page', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    Plan::factory()->create(['event_id' => $eventId]);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$eventId}/seating/plan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('view.plans', 0)
            ->where('view.selectedPlanId', null)
            ->has('view.categories', 0));
});

it('serves the beamer variant from the same prop', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/beamer")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/PlanBeamer')
            ->has('view.plans', 1)
            ->where('view.occupancy.places.'.$scene['booked'].'.state', 'booked'));
});

it('answers 403 to a planner without view-resources on every plan view endpoint, known or unknown', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);
    $unknown = (string) Str::ulid();

    foreach ([
        "/admin/events/{$scene['eventId']}/seating/plan",
        "/admin/events/{$scene['eventId']}/seating/beamer",
        "/admin/events/{$unknown}/seating/plan",
        '/admin/seating/plan',
        "/admin/seating/plans/{$scene['plan']->getKey()}/occupancy",
        "/admin/seating/plans/{$unknown}/occupancy",
    ] as $path) {
        $this->actingAs($planner)->get('http://admin.seating.test'.$path)->assertForbidden();
    }
});

it('answers 404 to an event or a plan outside the console scope', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [$operator] = seatingOperator(PLAN_VIEW_VIEWER);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pv-other']);
    $user = brandConsoleUser($other, PLAN_VIEW_VIEWER);
    resourcesConsoleSignIn($operator, $user, $other->getKey());

    $this->actingAs($user)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan")
        ->assertNotFound();
    $this->actingAs($user)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertNotFound();
});

it('answers the occupancy to view-resources, which the editor endpoint refuses', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk()
        ->assertJsonPath('places.'.$scene['booked'].'.state', 'booked')
        ->assertJsonPath('places.'.$scene['booked'].'.holderName', 'Berta Beispiel');

    // The editor's own endpoint stays manage-plans.
    $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertForbidden();
});

it('links the registration in the occupancy only for a viewer who may open registrations', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [$operator, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);
    $reader = seatingOperatorUser($operator, [...PLAN_VIEW_VIEWER, 'registration.view-registrations']);

    $path = "http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy";

    $this->actingAs($viewer)->getJson($path)
        ->assertJsonPath('places.'.$scene['booked'].'.registrationUrl', null);
    $this->actingAs($reader)->getJson($path)
        ->assertJsonPath('places.'.$scene['booked'].'.registrationUrl', route('admin.registrations.show', $scene['registrationId']));
});

it('marks the manage-plans holder so the page offers every saved view for rename and delete', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    PlanViewPreset::factory()->forPlan($scene['plan'])->create(['name' => 'Stage']);
    [, $planner] = seatingOperator([...PLAN_VIEW_VIEWER, 'resources.manage-plans']);

    $this->actingAs($planner)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('view.canManagePresets', true)
            ->has('view.presets', 1)
            ->where('view.presets.0.name', 'Stage')
            ->where('view.presets.0.mine', false));
});

it('redirects the entry to the selected event when it has a published plan', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey(), ConsoleSelection::SESSION_EVENT => $scene['eventId']])
        ->get('http://admin.seating.test/admin/seating/plan')
        ->assertRedirect(route('admin.events.seating.plan', $scene['eventId']));
});

it('lists the events that have a published plan when none is selected', function (): void {
    $brand = $this->withBrand();
    $scene = planViewScene($brand);
    $quiet = seatingEventWindow($brand, 'Quiet event');
    Plan::factory()->create(['event_id' => $quiet]);
    [, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);

    $this->actingAs($viewer)
        ->get('http://admin.seating.test/admin/seating/plan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/PlanEvents')
            ->has('events', 1)
            ->where('events.0.id', $scene['eventId'])
            ->where('events.0.name', 'SXLan 2027')
            ->where('events.0.plans', 1)
            ->where('events.0.brandName', null));
});

it('names PlansViewQuery on the "Plan view" entry, visible with view-resources and hidden without', function (): void {
    $this->withBrand();
    [$operator, $viewer] = seatingOperator(PLAN_VIEW_VIEWER);
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    $entry = collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'resources' && $item->url === '/admin/seating/plan');

    expect($entry->query)->toBe(PlansViewQuery::class);

    resourcesConsoleSignIn($operator, $viewer, resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    resourcesConsoleSignIn($operator, User::factory()->create(), resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
});
