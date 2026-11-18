<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Event\Models\Event;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\Team;

/**
 * Staffing's MCP tools (#659, ADR-0096): each stands for one `/v1` route and
 * runs its controller as the person. Helper names are prefixed `staffingMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/**
 * A person with every Staffing capability, the brand `sxlan` with the module
 * on and its event.
 *
 * @return array{0: User, 1: Brand, 2: Event}
 */
function staffingMcpWorld(): array
{
    [$operator, $user] = mcpPersonFor(array_map(static fn (Permission $case): string => $case->value, Permission::cases()));
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('staffing', $brand);

    return [$user, $brand, staffingPublishedEvent($brand)];
}

/** @return array{0: bool, 1: array<string, mixed>} */
function staffingMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

it('offers a tool for every planning endpoint and none for a helper\'s own acts', function (): void {
    $tools = collect(app(McpToolRegistry::class)->all())->where('module', 'staffing')->keyBy('route');

    expect($tools->keys()->sort()->values()->all())->toBe(collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.staffing.'))
        ->sort()->values()->all())
        ->and($tools)->toHaveCount(21)
        ->and($tools->contains(fn ($spec): bool => str_contains($spec->name, 'take') || str_contains($spec->name, 'give')))->toBeFalse();
});

it('marks exactly the reads of people as personal data, and every delete, publish, cancel, update and decline as destructive', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'staffing')->keyBy('name');

    expect($specs->filter->personalData->keys()->sort()->values()->all())->toBe(['get_staffing_crew', 'get_staffing_roster', 'search_staffing_members'])
        ->and($specs->filter->destructive->keys()->sort()->values()->all())->toBe([
            'cancel_staffing_shift', 'decline_staffing_assignment', 'delete_staffing_team', 'publish_staffing_shift',
            'release_staffing_assignment', 'remove_staffing_crew_from_team', 'remove_staffing_crew_member', 'set_staffing_crew_function', 'set_staffing_crew_seat',
            'update_staffing_shift', 'update_staffing_team',
        ]);
});

it('creates a team and a shift through the tools, as the person, and audits the call with the client', function (): void {
    [$user, $brand, $event] = staffingMcpWorld();
    app(ActingClient::class)->set('mcp', 'client-1');

    [$isError, $team] = staffingMcpCall('create_staffing_team', ['brand' => 'sxlan', 'event' => $event->getKey(), 'name' => 'Entrance', 'requiresApproval' => false]);
    expect($isError)->toBeFalse()->and($team['data']['name'])->toBe('Entrance');

    [$isError, $shift] = staffingMcpCall('create_staffing_shift', [
        'brand' => 'sxlan', 'event' => $event->getKey(), 'teamId' => $team['data']['id'], 'title' => 'Door', 'startsAt' => '2026-11-20T18:00:00', 'endsAt' => '2026-11-20T22:00:00',
        'roles' => [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]],
    ]);
    expect($isError)->toBeFalse()->and($shift['data']['state'])->toBe('draft');

    expect(Team::withoutBrandScope()->count())->toBe(1);

    $created = AuditLogEntry::query()->where('action', 'staffing.team-created')->sole();
    expect($created->actor_user_id)->toBe((string) $user->getKey())->and($created->context)->toMatchArray(['via' => 'mcp', 'via_id' => 'client-1']);
    expect(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->count())->toBe(2);
});

it('records who read the roster and who searched members, not what they saw', function (): void {
    [$user, , $event] = staffingMcpWorld();
    staffingApiPublishedShift($event);
    StafferMembership::query()->create(['user_id' => (string) Str::ulid()]);

    [$isError] = staffingMcpCall('get_staffing_roster', ['brand' => 'sxlan', 'event' => $event->getKey()]);
    expect($isError)->toBeFalse();
    [$isError] = staffingMcpCall('search_staffing_members', ['brand' => 'sxlan', 'event' => $event->getKey(), 'search' => 'a']);
    expect($isError)->toBeFalse();
    staffingMcpCall('list_staffing_teams', ['brand' => 'sxlan', 'event' => $event->getKey()]);

    $entries = AuditLogEntry::query()->where('action', 'extensibility.mcp.personal-data-read')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('actor_user_id')->unique()->all())->toBe([(string) $user->getKey()]);
});

it('writes nothing for a person without the capability, and says so without detail', function (): void {
    [$operator] = mcpPersonFor(['staffing.view-roster']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $this->activateModule('staffing', $brand);
    $event = staffingPublishedEvent($brand);

    [$isError, $data] = staffingMcpCall('create_staffing_team', ['brand' => 'sxlan', 'event' => $event->getKey(), 'name' => 'Entrance', 'requiresApproval' => false]);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')
        ->and(Team::withoutBrandScope()->count())->toBe(0);
});

it('assigns, runs dry on request, and releases through the tools', function (): void {
    [$user, , $event] = staffingMcpWorld();
    $made = staffingApiPublishedShift($event);
    $member = (string) Str::ulid();
    StafferMembership::query()->create(['user_id' => $member]);

    [, $dry] = staffingMcpCall('assign_staffing_member', ['brand' => 'sxlan', 'event' => $event->getKey(), 'role' => $made['role']->id, 'userId' => $member, 'dryRun' => true]);
    expect($dry['data']['state'])->toBe('accepted')->and(Assignment::withoutBrandScope()->count())->toBe(0);

    [$isError, $assigned] = staffingMcpCall('assign_staffing_member', ['brand' => 'sxlan', 'event' => $event->getKey(), 'role' => $made['role']->id, 'userId' => $member]);
    expect($isError)->toBeFalse()
        // The person is a user, so they are the lead on record.
        ->and(Assignment::withoutBrandScope()->sole()->assigned_by_user_id)->toBe((string) $user->getKey());

    [, $released] = staffingMcpCall('release_staffing_assignment', ['brand' => 'sxlan', 'event' => $event->getKey(), 'assignment' => $assigned['data']['id']]);
    expect($released['data']['state'])->toBe('released');
});
