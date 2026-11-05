<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleShellCache;
use Konventix\Platform\Operators\OperatorContext;

/**
 * Event contributes the console's event selector from its own provider
 * (ADR-0003: a module registers what it owns); Platform reads the registry
 * and imports nothing from here (ADR-0004).
 */
it('lists unarchived events for the console, newest first, narrowed by brand', function (): void {
    $sxlan = $this->withBrand();
    $early = Event::factory()->create(['name' => 'SXLan 2025', 'starts_at' => now()->subYear()]);
    $late = Event::factory()->create(['name' => 'SXLan 2026', 'starts_at' => now()->addMonth()]);
    Event::factory()->create(['name' => 'Gone', 'archived_at' => now()]);

    $xpertise = Brand::factory()->create(['slug' => 'xpertise']);
    app(BrandContext::class)->set($xpertise);
    $other = Event::factory()->create(['name' => 'Xpertise 2026']);

    $all = app(ConsoleEventSources::class)->eventsFor(null);
    $mine = app(ConsoleEventSources::class)->eventsFor($sxlan->getKey());

    expect(array_column($all, 'id'))->toContain($late->getKey(), $early->getKey(), $other->getKey())
        ->and(array_column($all, 'id'))->not->toContain(Event::withoutBrandScope()->where('name', 'Gone')->value('id'))
        ->and(array_column($mine, 'name'))->toBe(['SXLan 2026', 'SXLan 2025'])
        ->and($mine[0]['brandId'])->toBe($sxlan->getKey());
});

/**
 * The console header's live pill (#342): a second, independent contribution
 * on the same registry, shared as `admin.selection.running`
 * (`HandleInertiaRequests::consoleSelection()`). Brand-owned rows are
 * created before the admin-host request that reads them — such a request
 * resolves no brand and `BrandScope` hardens brand-owned queries to nothing
 * (ADR-0029, .ai/rules/tests.md) — and `eventsAdminOperator()`
 * (`tests/Helpers.php`) is the shared operator/admin fixture every console
 * test in this module already uses.
 */
it('lists a running event of the operator in the console shell props', function (): void {
    [$operator, $admin] = eventsAdminOperator();
    $brand = Brand::factory()->for($operator)->create();

    app(BrandContext::class)->set($brand);
    $event = Event::factory()->create(['name' => 'SXLan 2026', 'state' => EventLifecycleState::Running]);

    $this->actingAs($admin)
        ->get('http://admin.eventsadmin.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->count('admin.selection.running', 1)
            ->where('admin.selection.running.0.id', $event->getKey())
            ->where('admin.selection.running.0.name', 'SXLan 2026')
            ->where('admin.selection.running.0.brandId', $brand->getKey())
            ->where('admin.selection.running.0.slug', $event->slug)
            // The header links the pill without a wayfinder import (#653).
            ->where('admin.selection.running.0.url', route('admin.events.show', $event->getKey(), absolute: false))
            ->where('admin.dashboardUrl', route('admin.dashboard', absolute: false)));
});

it('lists nothing when no event is running', function (): void {
    [$operator, $admin] = eventsAdminOperator();
    $brand = Brand::factory()->for($operator)->create();

    app(BrandContext::class)->set($brand);
    Event::factory()->create(['state' => EventLifecycleState::Published]);

    $this->actingAs($admin)
        ->get('http://admin.eventsadmin.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.running', []));
});

it('never lists another operator\'s running event', function (): void {
    [, $admin] = eventsAdminOperator();
    $stranger = Operator::factory()->create();
    $strangerBrand = Brand::factory()->for($stranger)->create();

    app(BrandContext::class)->set($strangerBrand);
    Event::factory()->create(['name' => 'Stranger LAN', 'state' => EventLifecycleState::Running]);

    $this->actingAs($admin)
        ->get('http://admin.eventsadmin.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.running', []));
});

it('shows a new event in the cached console list at once', function (): void {
    [$operator] = eventsAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    app(BrandContext::class)->set($brand);
    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, null);
    Event::factory()->create(['name' => 'First']);
    $sources = app(ConsoleEventSources::class);
    expect(array_column($sources->eventsFor(null), 'name'))->toBe(['First']);

    Event::factory()->create(['name' => 'Second']);
    expect(array_column($sources->eventsFor(null), 'name'))->toContain('Second');

    Event::withoutBrandScope()->where('name', 'First')->first()->update(['state' => EventLifecycleState::Running]);
    expect(array_column($sources->runningFor(null), 'name'))->toBe(['First']);
});

it('never puts another operator\'s event into an operator\'s cached all-events list', function (): void {
    [$operator] = eventsAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    $strangerBrand = Brand::factory()->for(Operator::factory()->create())->create();

    app(BrandContext::class)->set($strangerBrand);
    Event::factory()->create(['name' => 'Stranger LAN']);
    app(BrandContext::class)->set($brand);
    Event::factory()->create(['name' => 'Mine']);

    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, null);

    $names = array_column(app(ConsoleEventSources::class)->eventsFor(null), 'name');

    // The entry itself, not the list filtered after it: the stored rows are
    // this operator's alone.
    $stored = app(ConsoleShellCache::class)->remember((string) $operator->getKey(), 'events:all', static fn (): array => []);

    expect($names)->toBe(['Mine'])
        ->and(array_column($stored, 'name'))->toBe(['Mine']);
});

/**
 * #672: starting and undoing a start both write the event row, and the row's
 * observer bumps the console shell's cache for the brand, so the pill never
 * shows a stale running event for up to the 120 s TTL.
 */
it('moves the cached running list at once on a start and on its undo', function (): void {
    [$operator] = eventsAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    app(BrandContext::class)->set($brand);
    app(OperatorContext::class)->set($operator);
    app(ConsoleScope::class)->resolve($operator, null);
    $event = Event::factory()->published()->create(['name' => 'SX31']);
    $sources = app(ConsoleEventSources::class);

    expect($sources->runningFor(null))->toBe([]);

    (new StartEvent)->handle($event);
    expect(array_column($sources->runningFor(null), 'name'))->toBe(['SX31']);

    (new UndoStartEvent)->handle($event->refresh());
    expect($sources->runningFor(null))->toBe([]);
});
