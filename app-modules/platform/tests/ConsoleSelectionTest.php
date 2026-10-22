<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Http\Middleware\SyncSelectionFromEventRoute;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;

/**
 * The operator picks a brand and an event once, in the shell, and every
 * list that spans brands or events reads that pick as its default filter
 * (ROADMAP second build order, slice 18). Held in the session on the
 * operator host — never in a brand cookie, the console has no brand
 * (ADR-0029).
 */
function selectionOperator(string $host = 'admin.selection.test'): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin']);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('shares an empty selection and the brand list on every console page', function (): void {
    [$operator, $admin] = selectionOperator();
    $brand = Brand::factory()->for($operator)->create(['name' => 'SXLan']);

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.brandId', null)
            ->where('admin.selection.eventId', null)
            // Contains rather than index 0: the list is alphabetical and the
            // suite's own brand carries a random name.
            ->where('admin.selection.brands', fn (Collection $brands): bool => $brands->contains(
                fn (array $entry): bool => $entry['id'] === $brand->getKey() && $entry['name'] === 'SXLan',
            )));
});

it('remembers the selected brand for the session', function (): void {
    [$operator, $admin] = selectionOperator();
    $brand = Brand::factory()->for($operator)->create();

    $this->actingAs($admin)
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => null])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.brandId', $brand->getKey()));
});

it('refuses a brand that does not exist', function (): void {
    [, $admin] = selectionOperator();

    $this->actingAs($admin)
        ->from('http://admin.selection.test/admin')
        ->put('http://admin.selection.test/admin/selection', ['brandId' => '01JZZZZZZZZZZZZZZZZZZZZZZ1'])
        ->assertSessionHasErrors(['brandId' => 'That brand is not one you hold a role on.']);
});

it('offers the events a module registered, narrowed to the selected brand', function (): void {
    [$operator, $admin] = selectionOperator();
    $sxlan = Brand::factory()->for($operator)->create(['slug' => 'sxlan']);
    $xpertise = Brand::factory()->for($operator)->create(['slug' => 'xpertise']);
    $sxlanEvent = (string) Str::ulid();
    $xpertiseEvent = (string) Str::ulid();

    app(ConsoleEventSources::class)->add(fn (?string $brandId): array => array_values(array_filter([
        ['id' => $sxlanEvent, 'name' => 'SXLan 2026', 'brandId' => $sxlan->getKey()],
        ['id' => $xpertiseEvent, 'name' => 'Xpertise 2026', 'brandId' => $xpertise->getKey()],
    ], fn (array $event): bool => $brandId === null || $event['brandId'] === $brandId)));

    $this->actingAs($admin)
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $sxlan->getKey()]);

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.eventsAvailable', true)
            ->count('admin.selection.events', 1)
            ->where('admin.selection.events.0.name', 'SXLan 2026'));
});

it('remembers an event of the selected brand for the session', function (): void {
    [$operator, $admin] = selectionOperator();
    $sxlan = Brand::factory()->for($operator)->create(['slug' => 'sxlan']);
    $sxlanEvent = (string) Str::ulid();

    app(ConsoleEventSources::class)->add(fn (?string $brandId): array => [
        ['id' => $sxlanEvent, 'name' => 'SXLan 2026', 'brandId' => $sxlan->getKey()],
    ]);

    $this->actingAs($admin)
        ->from('http://admin.selection.test/admin')
        ->put('http://admin.selection.test/admin/selection', [
            'brandId' => $sxlan->getKey(),
            'eventId' => $sxlanEvent,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.brandId', $sxlan->getKey())
            ->where('admin.selection.eventId', $sxlanEvent));
});

it('refuses an event no module offers at all', function (): void {
    [$operator, $admin] = selectionOperator();
    $sxlan = Brand::factory()->for($operator)->create(['slug' => 'sxlan']);

    $this->actingAs($admin)
        ->from('http://admin.selection.test/admin')
        ->put('http://admin.selection.test/admin/selection', [
            'brandId' => $sxlan->getKey(),
            'eventId' => (string) Str::ulid(),
        ])
        // The message, not just the key: a shape rule failing would also put
        // an error on `eventId` and hide that this branch never ran.
        ->assertSessionHasErrors(['eventId' => "That event is not one of the selected brand's."]);
});

it('refuses an event that belongs to a different brand than the selected one', function (): void {
    [$operator, $admin] = selectionOperator();
    $sxlan = Brand::factory()->for($operator)->create(['slug' => 'sxlan']);
    $xpertise = Brand::factory()->for($operator)->create(['slug' => 'xpertise']);
    $xpertiseEvent = (string) Str::ulid();

    // A source that ignores the brand it is handed: the brand the event
    // itself names is what has to decide.
    app(ConsoleEventSources::class)->add(fn (?string $brandId): array => [
        ['id' => $xpertiseEvent, 'name' => 'Xpertise 2026', 'brandId' => $xpertise->getKey()],
    ]);

    $this->actingAs($admin)
        ->from('http://admin.selection.test/admin')
        ->put('http://admin.selection.test/admin/selection', [
            'brandId' => $sxlan->getKey(),
            'eventId' => $xpertiseEvent,
        ])
        ->assertSessionHasErrors(['eventId' => "That event is not one of the selected brand's."]);
});

it('has no event selector until a module registers a source', function (): void {
    $sources = new ConsoleEventSources;

    expect($sources->hasAny())->toBeFalse()
        ->and($sources->eventsFor(null))->toBe([]);
});

it('reports no event selector to the shell when no module registered a source', function (): void {
    [, $admin] = selectionOperator();

    // Event's own source is registered at boot in every run, so the empty
    // case only exists if we put an empty registry in its place.
    app()->instance(ConsoleEventSources::class, new ConsoleEventSources);

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.eventsAvailable', false)
            ->where('admin.selection.events', []));
});

/**
 * Two events of one brand known to the selector.
 *
 * @return array{0: Brand, 1: string, 2: string}
 */
function selectionTwoEvents(Operator $operator): array
{
    $brand = Brand::factory()->for($operator)->create();
    $eventA = (string) Str::ulid();
    $eventB = (string) Str::ulid();

    app(ConsoleEventSources::class)->add(fn (?string $brandId): array => [
        ['id' => $eventA, 'name' => 'SX31', 'brandId' => $brand->getKey()],
        ['id' => $eventB, 'name' => 'SX32', 'brandId' => $brand->getKey()],
    ]);

    return [$brand, $eventA, $eventB];
}

it('follows an event switch to the same sub-page of the new event', function (): void {
    [$operator, $admin] = selectionOperator();
    [$brand, $eventA, $eventB] = selectionTwoEvents($operator);

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey(), ConsoleSelection::SESSION_EVENT => $eventA])
        ->from("http://admin.selection.test/admin/events/{$eventA}/entrance")
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => $eventB])
        ->assertRedirect("http://admin.selection.test/admin/events/{$eventB}/entrance");
});

it('falls back to the event desk when the sub-page needs more than the event', function (): void {
    [$operator, $admin] = selectionOperator();
    [$brand, $eventA, $eventB] = selectionTwoEvents($operator);

    Route::middleware(['web', 'auth', ResolveConsoleScope::class])
        ->get('/admin/events/{event}/__probe/{item}', fn () => 'x')
        ->name('admin.events.__probe');

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey(), ConsoleSelection::SESSION_EVENT => $eventA])
        ->from("http://admin.selection.test/admin/events/{$eventA}/__probe/7")
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => $eventB])
        ->assertRedirect("http://admin.selection.test/admin/events/{$eventB}");
});

it('goes to the events list when the event is cleared or the brand changes on an event page', function (): void {
    [$operator, $admin] = selectionOperator();
    [$brand, $eventA] = selectionTwoEvents($operator);
    $other = Brand::factory()->for($operator)->create();
    $from = "http://admin.selection.test/admin/events/{$eventA}/entrance";
    $session = [ConsoleSelection::SESSION_BRAND => $brand->getKey(), ConsoleSelection::SESSION_EVENT => $eventA];

    $this->actingAs($admin)->withSession($session)->from($from)
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => null])
        ->assertRedirect('http://admin.selection.test/admin/events');

    $this->actingAs($admin)->withSession($session)->from($from)
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $other->getKey(), 'eventId' => null])
        ->assertRedirect('http://admin.selection.test/admin/events');
});

it('stays on a list page after a switch', function (): void {
    [$operator, $admin] = selectionOperator();
    [$brand, , $eventB] = selectionTwoEvents($operator);

    $this->actingAs($admin)
        ->from('http://admin.selection.test/admin/registration-types')
        ->put('http://admin.selection.test/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => $eventB])
        ->assertRedirect('http://admin.selection.test/admin/registration-types');
});

it('sets the selection when an event page is opened directly', function (): void {
    [$operator, $admin] = selectionOperator();
    [$brand, , $eventB] = selectionTwoEvents($operator);

    Route::middleware(['web', 'auth', ResolveConsoleScope::class, SyncSelectionFromEventRoute::class])
        ->get('/admin/events/{event}/__direct', fn () => 'x');

    $this->actingAs($admin)->get("http://admin.selection.test/admin/events/{$eventB}/__direct")->assertOk();

    expect(session(ConsoleSelection::SESSION_EVENT))->toBe($eventB)
        ->and(session(ConsoleSelection::SESSION_BRAND))->toBe($brand->getKey());
});

it('does not select an event the console scope does not reach', function (): void {
    [$operator, $admin] = selectionOperator();
    // Another operator's brand. A bare `Brand::factory()` reuses whichever
    // operator exists, in no defined order, so it is only sometimes foreign.
    $foreign = Brand::factory()->for(Operator::factory())->create();
    $foreignEvent = (string) Str::ulid();

    app(ConsoleEventSources::class)->add(fn (?string $brandId): array => [
        ['id' => $foreignEvent, 'name' => 'Elsewhere', 'brandId' => $foreign->getKey()],
    ]);

    Route::middleware(['web', 'auth', ResolveConsoleScope::class, SyncSelectionFromEventRoute::class])
        ->get('/admin/events/{event}/__direct', fn () => 'x');

    $this->actingAs($admin)->get("http://admin.selection.test/admin/events/{$foreignEvent}/__direct");

    expect(session(ConsoleSelection::SESSION_EVENT))->toBeNull();
});

it('tells the bar that the selection does not apply on operator pages', function (): void {
    [$operator, $admin] = selectionOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $permission = PermissionModel::query()->firstOrCreate(['name' => 'platform.view-brands', 'guard_name' => 'web']);
    Role::query()->where('name', 'Operator Admin')->where('brand_id', $operator->getKey())->firstOrFail()->givePermissionTo($permission);
    $registrar->setPermissionsTeamId(null);

    $this->actingAs($admin)
        ->get('http://admin.selection.test/admin/brands')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('admin.selection.applies', false));
});
