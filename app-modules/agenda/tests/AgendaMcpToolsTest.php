<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Agenda\Enums\Permission;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\Track;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Event\Models\Event;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * Agenda's MCP tools (#662, ADR-0096): each stands for one `/v1` route and
 * runs its controller as the person. Helper names are prefixed `agendaMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/**
 * A person holding `$permissions` through an operator-level role, the brand
 * `sxlan` with Agenda on, and its event.
 *
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand, 2: Event}
 */
function agendaMcpWorld(array $permissions = [Permission::ManageAgenda->value]): array
{
    [$operator, $user] = mcpPersonFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('agenda', $brand);

    return [$user, $brand, agendaPublishedEvent($brand)];
}

/** @return list<string> */
function agendaMcpListed(): array
{
    return collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->filter(fn (string $name): bool => str_contains($name, 'agenda'))->sort()->values()->all();
}

/** @return array{0: bool, 1: array<string, mixed>} */
function agendaMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

it('offers a tool for every endpoint, with the hints that match what it does', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'agenda')->keyBy('name');

    expect($specs->pluck('route')->sort()->values()->all())->toBe(collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.agenda.'))
        ->sort()->values()->all())
        ->and($specs)->toHaveCount(12)
        // Every whole-set replacement says so, and warns before it is called.
        ->and($specs->only(['set_agenda_tracks', 'set_agenda_places', 'set_agenda_competition_selection'])->every(fn ($spec): bool => $spec->destructive && str_contains((string) $spec->description, 'not named')))->toBeTrue()
        ->and($specs->filter->destructive->keys()->sort()->values()->all())->toBe([
            'cancel_agenda_item', 'delete_agenda_item', 'publish_agenda_item', 'set_agenda_competition_selection',
            'set_agenda_places', 'set_agenda_tracks', 'update_agenda_item',
        ])
        ->and($specs->filter->personalData)->toBeEmpty();
});

it('lists the tools only to a person whose role holds the capability, and only for a brand that has the module on', function (): void {
    [, $brand] = agendaMcpWorld();

    expect(agendaMcpListed())->toHaveCount(12);

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('agenda'));
    expect(agendaMcpListed())->toBe([]);
});

it('lists no Agenda tool to a person without the role', function (): void {
    agendaMcpWorld(['faq.manage-entries']);

    expect(agendaMcpListed())->toBe([]);
});

it('creates, publishes and replaces through the tools as the person, and audits the call with the client', function (): void {
    [$user, , $event] = agendaMcpWorld();
    app(ActingClient::class)->set('mcp', 'client-1');

    [$isError, $track] = agendaMcpCall('set_agenda_tracks', ['brand' => 'sxlan', 'event' => $event->getKey(), 'tracks' => [['name' => 'Main', 'position' => 0]]]);
    expect($isError)->toBeFalse()->and($track['data'][0]['name'])->toBe('Main');

    [$isError, $item] = agendaMcpCall('create_agenda_item', [
        'brand' => 'sxlan', 'event' => $event->getKey(), 'title' => 'Soldering', 'trackId' => $track['data'][0]['id'], 'startsAt' => '2026-11-20T15:00:00+01:00',
    ]);
    expect($isError)->toBeFalse()->and($item['data']['state'])->toBe('draft');

    [$isError, $published] = agendaMcpCall('publish_agenda_item', ['brand' => 'sxlan', 'event' => $event->getKey(), 'item' => $item['data']['id']]);
    expect($isError)->toBeFalse()->and($published['data']['state'])->toBe('published');

    $created = AuditLogEntry::query()->where('action', 'agenda.item-published')->sole();
    expect($created->actor_user_id)->toBe((string) $user->getKey())->and($created->context)->toMatchArray(['via' => 'mcp', 'via_id' => 'client-1'])
        ->and(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->count())->toBe(3);

    [$isError, $refused] = agendaMcpCall('delete_agenda_item', ['brand' => 'sxlan', 'event' => $event->getKey(), 'item' => $item['data']['id']]);
    expect($isError)->toBeTrue()->and(AgendaItem::withoutBrandScope()->count())->toBe(1);
});

it('runs a replacement dry on request and changes nothing', function (): void {
    [, , $event] = agendaMcpWorld();
    Track::factory()->forEvent($event->getKey())->create(['name' => 'Kept']);

    [$isError, $dry] = agendaMcpCall('set_agenda_tracks', ['brand' => 'sxlan', 'event' => $event->getKey(), 'tracks' => [], 'dryRun' => true]);

    expect($isError)->toBeFalse()->and($dry['data'])->toBe([])
        ->and(Track::withoutBrandScope()->pluck('name')->all())->toBe(['Kept'])
        ->and(agendaApiAudited())->toBe([]);
});

it('writes nothing for a person without the capability, even when they call a tool by name', function (): void {
    [, , $event] = agendaMcpWorld(['faq.manage-entries']);

    [$isError, $data] = agendaMcpCall('create_agenda_item', ['brand' => 'sxlan', 'event' => $event->getKey(), 'title' => 'X', 'startsAt' => '2026-11-20T15:00:00+01:00']);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')->and(AgendaItem::withoutBrandScope()->count())->toBe(0);
});

it('keeps a person with a role at one brand out of another brand\'s event', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'mine']);
    $theirs = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'theirs']);
    $gate = app(ModuleGate::class);

    foreach ([$mine, $theirs] as $brand) {
        Feature::for($brand)->activate($gate->featureName('agenda'));
    }

    // The role holds Agenda's capability at `mine` only.
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($mine->getKey());

    foreach (['platform.access-admin', Permission::ManageAgenda->value] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Editor', 'guard_name' => 'web', 'brand_id' => $mine->getKey()]);
    $role->givePermissionTo(['platform.access-admin', Permission::ManageAgenda->value]);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    app(BrandContext::class)->set($theirs);
    $foreign = agendaPublishedEvent($theirs);
    app(BrandContext::class)->set($mine);
    $own = agendaPublishedEvent($mine);

    expect(agendaMcpListed())->toHaveCount(12);

    // Another brand's slug is not one this person may enter, and another brand's event
    // is not found under their own brand: neither writes anything.
    foreach ([['theirs', $foreign], ['mine', $foreign]] as [$slug, $event]) {
        [$isError, $answer] = agendaMcpCall('create_agenda_item', ['brand' => $slug, 'event' => $event->getKey(), 'title' => 'Theirs', 'startsAt' => '2026-11-20T15:00:00+01:00']);
        expect($isError)->toBeTrue()->and($answer['code'])->toBe('not_found');
    }

    expect(AgendaItem::withoutBrandScope()->count())->toBe(0);

    [$isError] = agendaMcpCall('create_agenda_item', ['brand' => 'mine', 'event' => $own->getKey(), 'title' => 'Mine', 'startsAt' => '2026-11-20T15:00:00+01:00']);
    expect($isError)->toBeFalse()->and(AgendaItem::withoutBrandScope()->pluck('title')->all())->toBe(['Mine']);
});
