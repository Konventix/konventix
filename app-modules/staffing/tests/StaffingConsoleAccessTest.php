<?php

declare(strict_types=1);

use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\StaffingEventsQuery;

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

it('opens the event of the console selection directly and keeps the chooser otherwise (#808)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $url = "http://{$operator->admin_host}/admin/staffing";

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey(), ConsoleSelection::SESSION_EVENT => $summary->event_id]);

    $this->get($url)->assertRedirect(route('admin.events.staffing.index', ['event' => $summary->event_id]));
    $this->get($url.'?brand=all')->assertOk()->assertInertia(fn ($page) => $page->component('admin/staffing/Index'));

    $this->withSession([ConsoleSelection::SESSION_EVENT => null]);
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('admin/staffing/Index'));

    $this->withSession([ConsoleSelection::SESSION_EVENT => 'not-an-event-of-the-scope']);
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('admin/staffing/Index'));
});

it('counts only published, live shifts per event on the chooser', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $make = fn (string $start, string $end) => app(CreateShift::class)->handle($summary, $team, staffingInput($team->id, $start, $end));
    app(PublishShift::class)->handle($make('2026-11-20T16:00:00', '2026-11-20T17:00:00'));
    $make('2026-11-20T17:00:00', '2026-11-20T18:00:00');
    app(CancelShift::class)->handle(app(PublishShift::class)->handle($make('2026-11-20T18:00:00', '2026-11-20T19:00:00')), actorUserId: null);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")
        ->assertInertia(fn ($page) => $page->where('events.0.shifts', 1)->where('events.0.teams', 1));
});

it('lists no event of another brand\'s operator on the chooser', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    staffingSummary()->update(['name' => 'Mine']);

    $foreign = Brand::factory()->create(['operator_id' => Operator::factory(), 'slug' => 'sc-foreign']);
    $this->withBrand($foreign);
    $this->activateModule('staffing', $foreign);
    staffingSummary()->update(['name' => 'Theirs']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")
        ->assertInertia(fn ($page) => $page->where('events', fn ($events): bool => collect($events)->pluck('name')->all() === ['Mine']));
});

it('puts Staffing in the admin navigation behind the chooser Query', function (): void {
    $items = app(NavigationRegistry::class)->all()->filter(fn ($item): bool => $item->module === 'staffing');

    expect($items)->toHaveCount(1)
        ->and($items->first()->url)->toBe('/admin/staffing')
        ->and($items->first()->query)->toBe(StaffingEventsQuery::class)
        ->and($items->first()->area)->toBe(NavigationItem::AREA_ADMIN);
});

it('materialises no Staffing roles from permissions:sync while the module is off, and does once it is on', function (): void {
    $brand = $this->withBrand();

    $this->artisan('permissions:sync')->assertSuccessful();
    expect(Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.lead')->exists())->toBeFalse();

    $this->activateModule('staffing', $brand);
    $this->artisan('permissions:sync')->assertSuccessful();
    expect(Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.lead')->exists())->toBeTrue();
});
