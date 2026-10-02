<?php

declare(strict_types=1);

use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Team;

/**
 * The console's front door for Staffing (design §4, ADR-0029): the two
 * default roles a brand gets on activation, the event chooser, and the two
 * refusals every console screen owes — 404 outside the scope or with the
 * module off, 403 without the capability.
 */
it('materialises Staffing Lead and Helper with console entry when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['staffing' => true]);

    $lead = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.lead')->firstOrFail();
    $helper = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.helper')->firstOrFail();
    expect($lead->permissions->pluck('name')->sort()->values()->all())->toBe(collect([...array_map(fn ($c) => $c->value, Permission::cases()), 'platform.access-admin'])->sort()->values()->all())
        ->and($helper->permissions->pluck('name')->sort()->values()->all())->toBe(['platform.access-admin', 'staffing.claim-own-shifts', 'staffing.view-roster']);
});

it('lists the scope\'s events with team and shift counts, 404s when the module is off', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    Team::factory()->forEvent($summary->event_id)->create();

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")->assertNotFound();

    $this->activateModule('staffing', $brand);
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")
        ->assertInertia(fn ($page) => $page->component('admin/staffing/Index')->where('events.0.eventId', $summary->event_id)->where('events.0.teams', 1));
});

it('403s without the capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")->assertForbidden();
});

it('defaults the staffing event list to the console selection and lets it deviate (#379)', function (): void {
    $sx31 = $this->withBrand();
    $this->activateModule('staffing', $sx31);
    [$operator, $admin] = staffingConsoleOperator($sx31);
    $sx31Event = staffingSummary();
    $sx31Event->update(['name' => 'SX31 Fest']);

    $other = $this->withBrand(Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other-379']));
    $this->activateModule('staffing', $other);
    $otherEvent = staffingSummary();
    $otherEvent->update(['name' => 'Other Fest']);

    $url = "http://{$operator->admin_host}/admin/staffing";
    $names = fn ($events) => collect($events)->pluck('name')->sort()->values()->all();

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', $sx31->getKey())
            ->where('events', fn ($events) => $names($events) === ['SX31 Fest']));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', null)
            ->where('events', fn ($events) => $names($events) === ['Other Fest', 'SX31 Fest']));
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('events', fn ($events) => $names($events) === ['Other Fest']));
});
