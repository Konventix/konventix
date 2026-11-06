<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Event\Models\Event;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Seating plans and categories in the console search (#677): the two console
 * lists' own Queries, by name, linking to the editors their one capability
 * opens each.
 */
function resourcesSearchSetup(array $permissions = ['platform.access-admin', 'resources.manage-plans', 'resources.manage-resource-types']): array
{
    [$operator, $admin] = eventsAdminOperator($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'res-search-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'res-search-b', 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('resources'));
    }

    return [$operator, $admin, $a, $b];
}

/** The event id of a window projected for the brand. */
function resourcesSearchEvent(Brand $brand, string $name = 'Spring LAN', ?string $eventId = null): string
{
    app(BrandContext::class)->set($brand);

    return seatingEventWindow($brand, $name, $eventId);
}

/** @param array<string, mixed> $session */
function resourcesSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.eventsadmin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    expect($json['incomplete'])->toBeFalse();

    return $json;
}

/** @return list<array<string, mixed>> */
function resourcesSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function resourcesSearchTitles(array $answer, string $type): array
{
    return array_column(resourcesSearchRows($answer, $type), 'title');
}

it('finds a plan by name and shows the list\'s event, floor and places, linking to the editor', function (): void {
    [, $admin, $a] = resourcesSearchSetup();
    $eventId = resourcesSearchEvent($a);
    $plan = seatingPlan($eventId, ['name' => 'Main Hall', 'floor_label' => 'Ground floor']);

    $answer = resourcesSearchJson($admin, 'q=main+hall');
    $row = resourcesSearchRows($answer, 'plan')[0];

    expect(resourcesSearchTitles($answer, 'plan'))->toBe(['Main Hall'])
        ->and($row)->toMatchArray([
            'id' => $plan->getKey(),
            'url' => '/admin/plans/'.$plan->getKey().'/edit',
            'subtitle' => 'Spring LAN · Ground floor · 0 places',
            'badge' => 'Draft',
            'personal' => false,
        ])
        ->and($answer['groups'][0]['label'])->toBe('Seating plans');

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('finds a category by name and shows the list\'s slug, event and places, linking to the editor', function (): void {
    [, $admin, $a] = resourcesSearchSetup();
    $eventId = resourcesSearchEvent($a);
    $type = seatingCategory($eventId, 'premium-seat');

    $answer = resourcesSearchJson($admin, 'q=premium');
    $row = resourcesSearchRows($answer, 'resource-type')[0];

    expect(resourcesSearchTitles($answer, 'resource-type'))->toBe(['Premium-Seat'])
        ->and($row)->toMatchArray([
            'id' => $type->getKey(),
            'url' => '/admin/resource-types/'.$type->getKey().'/edit',
            'subtitle' => 'premium-seat · Spring LAN · 0 bookable places',
            'personal' => false,
        ]);

    test()->actingAs($admin)->get('http://admin.eventsadmin.test'.$row['url'])->assertOk();
});

it('offers each group only with its own capability, and no error without either', function (): void {
    [, , $a] = resourcesSearchSetup();
    $eventId = resourcesSearchEvent($a);
    seatingPlan($eventId, ['name' => 'Gated Hall']);
    seatingCategory($eventId, 'gated-seat');

    $none = brandConsoleUser($a, ['platform.access-admin']);
    $plansOnly = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans']);
    $typesOnly = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-resource-types']);

    expect(resourcesSearchJson($none, 'q=gated')['groups'])->toBe([])
        ->and(resourcesSearchTitles(resourcesSearchJson($plansOnly, 'q=gated'), 'plan'))->toBe(['Gated Hall'])
        ->and(resourcesSearchTitles(resourcesSearchJson($plansOnly, 'q=gated'), 'resource-type'))->toBe([])
        ->and(resourcesSearchTitles(resourcesSearchJson($typesOnly, 'q=gated'), 'resource-type'))->toBe(['Gated-Seat'])
        ->and(resourcesSearchTitles(resourcesSearchJson($typesOnly, 'q=gated'), 'plan'))->toBe([]);
});

it('stays inside the brands of the person, including another brand\'s identical names', function (): void {
    [, $admin, $a, $b] = resourcesSearchSetup();
    $mine = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans', 'resources.manage-resource-types']);
    $planA = seatingPlan(resourcesSearchEvent($a), ['name' => 'Twin Hall']);
    $typeA = seatingCategory(resourcesSearchEvent($a), 'twin');
    $planB = seatingPlan(resourcesSearchEvent($b), ['name' => 'Twin Hall']);
    $typeB = seatingCategory(resourcesSearchEvent($b), 'twin');

    $own = resourcesSearchJson($mine, 'q=twin');
    $all = resourcesSearchJson($admin, 'q=twin');
    $picked = resourcesSearchJson($admin, 'q=twin&scope=brand', [ConsoleSelection::SESSION_BRAND => $b->getKey()]);

    expect(array_column(resourcesSearchRows($own, 'plan'), 'id'))->toBe([$planA->getKey()])
        ->and(array_column(resourcesSearchRows($own, 'resource-type'), 'id'))->toBe([$typeA->getKey()])
        ->and(array_column(resourcesSearchRows($all, 'plan'), 'id'))->toEqualCanonicalizing([$planA->getKey(), $planB->getKey()])
        ->and(array_column(resourcesSearchRows($picked, 'plan'), 'id'))->toBe([$planB->getKey()])
        ->and(array_column(resourcesSearchRows($picked, 'resource-type'), 'id'))->toBe([$typeB->getKey()]);
});

it('treats % and _ in the term as themselves', function (): void {
    [, $admin, $a] = resourcesSearchSetup();
    $eventId = resourcesSearchEvent($a);
    seatingPlan($eventId, ['name' => '100% Hall']);
    seatingPlan($eventId, ['name' => '100 Hall']);
    seatingPlan($eventId, ['name' => 'Snake_case Hall']);
    seatingPlan($eventId, ['name' => 'Snakexcase Hall']);
    seatingCategory($eventId, 'vip_row');
    seatingCategory($eventId, 'vipxrow');

    $percent = resourcesSearchJson($admin, 'q='.urlencode('100%'));
    $under = resourcesSearchJson($admin, 'q='.urlencode('e_c'));
    $slugUnder = resourcesSearchJson($admin, 'q='.urlencode('p_r'));

    expect(resourcesSearchTitles($percent, 'plan'))->toBe(['100% Hall'])
        ->and(resourcesSearchTitles($under, 'plan'))->toBe(['Snake_case Hall'])
        ->and(resourcesSearchTitles($slugUnder, 'resource-type'))->toBe(['Vip_Row']);
});

it('narrows to the picked event', function (): void {
    [, $admin, $a] = resourcesSearchSetup();
    app(BrandContext::class)->set($a);
    $event = Event::factory()->create();
    $inEvent = seatingPlan(resourcesSearchEvent($a, 'Picked', (string) $event->getKey()), ['name' => 'Pick Hall One']);
    seatingPlan(resourcesSearchEvent($a, 'Other'), ['name' => 'Pick Hall Two']);
    $typeIn = seatingCategory((string) $event->getKey(), 'pick-one');
    seatingCategory(resourcesSearchEvent($a, 'Other'), 'pick-two');

    $answer = resourcesSearchJson($admin, 'q=pick&scope=event', [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $event->getKey()]);

    expect(array_column(resourcesSearchRows($answer, 'plan'), 'id'))->toBe([$inEvent->getKey()])
        ->and(array_column(resourcesSearchRows($answer, 'resource-type'), 'id'))->toBe([$typeIn->getKey()]);
});

it('asks the database the same number of questions for one hit and for many', function (): void {
    [, $admin, $a] = resourcesSearchSetup();
    $eventId = resourcesSearchEvent($a);
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        resourcesSearchJson($admin, 'q=budget');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    seatingPlan($eventId, ['name' => 'Budget 1']);
    seatingCategory($eventId, 'budget-1');
    $count();
    $one = $count();
    foreach (range(2, 9) as $n) {
        seatingPlan(resourcesSearchEvent($a, "Event {$n}"), ['name' => "Budget {$n}"]);
        seatingCategory(resourcesSearchEvent($a, "Event {$n}"), "budget-{$n}");
    }

    expect($count())->toBe($one);
});
