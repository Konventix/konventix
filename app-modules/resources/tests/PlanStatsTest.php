<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Resources\Models\ResourceType;

/**
 * #92 (D3): the seat numbers behind the Event dashboard's
 * `resources/EventSeatsCard`, read through `EventPlanSeatsQuery`. Helpers come
 * from `Helpers.php` (`seating*`); every brand-owned row is created before the
 * admin-host request (.ai/rules/tests.md).
 */
function planStatsUrl(string $event): string
{
    return "http://admin.seating.test/admin/events/{$event}/seat-stats";
}

it('counts booked, held, blocked and free seats per published plan, with a total', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $window = seatingWindow($eventId);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $hall = seatingPublishedPlan($eventId, $type, 5);
    $hall['plan']->forceFill(['name' => 'Hall A'])->save();
    seatingOccupy($hall['places'][0]);
    seatingOccupy($hall['places'][1]);
    seatingHold($hall['places'][2], $window);
    $hall['places'][3]->forceFill(['blocked' => true])->save();
    // A blocked place that is also booked still counts once, as blocked.
    seatingOccupy($hall['places'][3]);

    $annex = seatingPublishedPlan($eventId, $type, 2);
    $annex['plan']->forceFill(['name' => 'Hall B', 'floor_label' => 'Floor 1'])->save();

    // Not counted: an unpublished plan, a released booking, a plan of another event.
    seatingPublishedPlan($eventId, $type, 4, published: false);
    $released = seatingOccupy($annex['places'][1]);
    $released->forceFill(['state' => 'released'])->save();
    seatingPublishedPlan(seatingEventWindow($brand), ResourceType::factory()->forEvent($eventId)->create(), 3);

    $response = $this->actingAs($admin)->getJson(planStatsUrl($eventId))->assertOk();
    $plans = collect($response->json('plans'))->keyBy('name');

    expect($plans)->toHaveCount(2)
        ->and($plans['Hall A'])->toMatchArray(['places' => 5, 'booked' => 2, 'held' => 1, 'blocked' => 1, 'free' => 1])
        ->and($plans['Hall B'])->toMatchArray(['places' => 2, 'booked' => 0, 'held' => 0, 'blocked' => 0, 'free' => 2, 'floorLabel' => 'Floor 1'])
        ->and($response->json('total'))->toMatchArray(['places' => 7, 'booked' => 2, 'held' => 1, 'blocked' => 1, 'free' => 3]);
});

it('reads no plans for an event with only an unpublished plan, or none at all', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    seatingPublishedPlan($eventId, $type, 3, published: false);

    $this->actingAs($admin)->getJson(planStatsUrl($eventId))
        ->assertOk()
        ->assertJson(['plans' => [], 'total' => ['places' => 0, 'free' => 0]]);

    $this->actingAs($admin)->getJson(planStatsUrl((string) Str::ulid()))
        ->assertOk()
        ->assertJson(['plans' => []]);
});

it('forbids an account without the view-resources capability', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    seatingPublishedPlan($eventId, ResourceType::factory()->forEvent($eventId)->create(), 2);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    $this->actingAs($admin)->getJson(planStatsUrl($eventId))->assertForbidden();
});

it('does not read a plan of a brand outside the console', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $built = seatingPublishedPlan($eventId, $type, 3);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    DB::table('resource_plans')->where('id', $built['plan']->getKey())->update(['brand_id' => $foreign->id]);

    $this->actingAs($admin)->getJson(planStatsUrl($eventId))
        ->assertOk()
        ->assertJson(['plans' => []]);
});
