<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\Sponsor;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sponsoring's MCP tools (#664, ADR-0096): each stands for one `/v1` route
 * and runs its controller as the person. Helper names are prefixed
 * `sponsoringMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
    Storage::fake('media');
});

/**
 * A person holding `$permissions`, the brand `sxlan` with the module on and
 * an event of it.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Brand, 1: string, 2: User}
 */
function sponsoringMcpWorld(?array $permissions = null): array
{
    [$operator, $user] = mcpPersonFor($permissions ?? array_map(static fn (Permission $case): string => $case->value, Permission::cases()));
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('sponsoring', $brand);

    return [$brand, sponsoringEvent($brand), $user];
}

/** @return list<string> */
function sponsoringMcpNames(): array
{
    return collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();
}

/** @return array{0: bool, 1: array<string, mixed>} */
function sponsoringMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

it('offers a tool for every sponsoring endpoint and for the media list', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all());
    $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => (string) $route->getName());

    $sponsoring = $specs->where('module', 'sponsoring');
    $expected = $routes->filter(fn (string $name): bool => in_array($name, ['api.v1.sponsors.index', 'api.v1.sponsors.store', 'api.v1.sponsors.update', 'api.v1.sponsors.destroy', 'api.v1.events.sponsors.show', 'api.v1.events.sponsors.set', 'api.v1.competitions.sponsors.show', 'api.v1.competitions.sponsors.set'], true));

    expect($sponsoring->pluck('route')->sort()->values()->all())->toBe($expected->sort()->values()->all())
        ->and($sponsoring)->toHaveCount(8)
        ->and($specs->firstWhere('name', 'list_media')->module)->toBe('platform');
});

it('marks every update, delete and whole-set selection destructive, and says what a partial list does', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'sponsoring')->keyBy('name');

    expect($specs->filter->destructive->keys()->sort()->values()->all())->toBe(['delete_sponsor', 'set_competition_sponsors', 'set_event_sponsors', 'update_sponsor'])
        ->and($specs->filter->personalData)->toHaveCount(0)
        ->and($specs['set_event_sponsors']->description)->toContain('not named are removed')
        ->and($specs['set_competition_sponsors']->description)->toContain('not named are removed');
});

it('shows the sponsoring tools only to a person whose role allows them', function (): void {
    // Selecting only: the selection tools, not the sponsor list or its writes.
    sponsoringMcpWorld(['sponsoring.select-event-sponsors']);

    expect(sponsoringMcpNames())->toContain('get_event_sponsors', 'set_event_sponsors', 'get_competition_sponsors', 'set_competition_sponsors')
        ->not->toContain('list_sponsors', 'create_sponsor', 'update_sponsor', 'delete_sponsor', 'list_media');
});

it('shows the sponsor list and writes to a sponsor manager, and the media list to whoever may view media', function (): void {
    sponsoringMcpWorld(['sponsoring.manage-sponsors', 'platform.view-media']);

    expect(sponsoringMcpNames())->toContain('list_sponsors', 'create_sponsor', 'update_sponsor', 'delete_sponsor', 'list_media')
        ->not->toContain('set_event_sponsors', 'get_event_sponsors');
});

it('shows none of them to a person without a role, and none while the module is off for every brand', function (): void {
    mcpPersonFor([]);
    expect(sponsoringMcpNames())->toBe([]);

    [$brand] = sponsoringMcpWorld();
    expect(sponsoringMcpNames())->toContain('list_sponsors');

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('sponsoring'));
    expect(sponsoringMcpNames())->not->toContain('list_sponsors', 'set_event_sponsors');
});

it('creates a sponsor as the person, dry run first, and audits the call with the client', function (): void {
    [$brand, , $user] = sponsoringMcpWorld();
    $logo = sponsoringLogo($brand);
    $args = ['brand' => 'sxlan', 'name' => 'Hexatech', 'url' => 'https://hexatech.example', 'logoMediaId' => $logo, 'active' => true];

    [$isError, $dry] = sponsoringMcpCall('create_sponsor', [...$args, 'dryRun' => true]);
    expect($isError)->toBeFalse()->and($dry['data']['name'])->toBe('Hexatech')
        ->and(Sponsor::withoutBrandScope()->count())->toBe(0)
        ->and(sponsoringApiAudited())->toBe([]);

    [$isError, $made] = sponsoringMcpCall('create_sponsor', $args);
    expect($isError)->toBeFalse()->and(Sponsor::withoutBrandScope()->count())->toBe(1);

    $entry = AuditLogEntry::query()->where('action', 'sponsoring.sponsor-created')->sole();
    expect($entry->subject_id)->toBe($made['data']['id'])
        ->and($entry->actor_user_id)->toBe((string) $user->getKey())
        ->and(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->count())->toBe(2);
});

it('writes nothing for a person without the capability, and says so without detail', function (): void {
    [$brand] = sponsoringMcpWorld(['sponsoring.select-event-sponsors']);

    [$isError, $data] = sponsoringMcpCall('create_sponsor', ['brand' => 'sxlan', 'name' => 'X', 'url' => 'https://x.example', 'logoMediaId' => sponsoringLogo($brand)]);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')
        ->and(Sponsor::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'sponsoring.sponsor-created')->count())->toBe(0);
});

it('replaces an event\'s selection through the tool, dropping the sponsors not named', function (): void {
    [$brand, $event] = sponsoringMcpWorld();
    [$a, $b] = [sponsoringApiSponsor($brand, 'A'), sponsoringApiSponsor($brand, 'B')];

    sponsoringMcpCall('set_event_sponsors', ['brand' => 'sxlan', 'event' => $event, 'sponsorIds' => [$a->id, $b->id]]);
    [, $after] = sponsoringMcpCall('set_event_sponsors', ['brand' => 'sxlan', 'event' => $event, 'sponsorIds' => [$b->id]]);

    expect($after['data']['sponsorIds'])->toBe([$b->id])
        ->and(sponsoringSelectionOf($event))->toBe([$b->id]);
});

it('lets the default Sponsor Manager list the media of their own brand, and only that one (#664)', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'mine']);
    $theirs = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'theirs']);
    app(BrandContext::class)->set($mine);
    test()->activateModule('sponsoring', $mine);

    // The shipped default, materialized the way activation and `permissions:sync` do.
    app(MaterializeDefaultRoles::class)->handle($mine);
    $role = Role::query()->where('brand_id', $mine->getKey())->where('default_key', 'sponsoring.sponsor-manager')->firstOrFail();
    app(PermissionRegistrar::class)->setPermissionsTeamId($mine->getKey());
    $user->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $own = sponsoringLogo($mine);
    sponsoringLogo($theirs);

    expect(sponsoringMcpNames())->toContain('list_media', 'list_sponsors', 'create_sponsor');

    [$isError, $data] = sponsoringMcpCall('list_media', ['brand' => 'mine']);
    expect($isError)->toBeFalse()->and(array_column($data['data'], 'id'))->toBe([$own]);

    [$isError] = sponsoringMcpCall('list_media', ['brand' => 'theirs']);
    expect($isError)->toBeTrue();
});

it('keeps list_media away from the Event Sponsors default', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'mine']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('sponsoring', $brand);
    app(MaterializeDefaultRoles::class)->handle($brand);
    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'sponsoring.event-sponsors')->firstOrFail();
    app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    $user->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    expect(sponsoringMcpNames())->not->toContain('list_media', 'list_sponsors');
});
