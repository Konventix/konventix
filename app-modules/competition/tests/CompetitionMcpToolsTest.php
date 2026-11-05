<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Competition's MCP tools (#666, ADR-0096): each stands for one `/v1` route
 * and runs its controller as the person. Helper names are prefixed
 * `competitionMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/**
 * A person holding `$permissions`, the brand `sxlan` with Competition on, its
 * event and a discipline.
 *
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand, 2: string, 3: Discipline}
 */
function competitionMcpWorld(array $permissions = ['competition.view-competitions', 'competition.manage-competitions', 'competition.manage-disciplines']): array
{
    [$operator, $user] = mcpPersonFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('competition', $brand);

    return [$user, $brand, competitionConsoleEvent($brand), Discipline::factory()->create(['name' => 'Rocket Cars', 'slug' => 'rocket-cars'])];
}

/**
 * Modules start switched off for a brand: switch the given ones on (all gateable ones by default).
 *
 * @param  list<string>|null  $modules
 */
function competitionMcpModulesOn(Brand $brand, ?array $modules = null): void
{
    $gate = app(ModuleGate::class);

    foreach ($modules ?? $gate->gateableModuleNames() as $module) {
        Feature::for($brand)->activate($gate->featureName($module));
    }
}

/** @return array{0: bool, 1: array<string, mixed>} */
function competitionMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

it('offers a tool for every planning endpoint and none for the desk, the entrants or the stages', function (): void {
    $tools = collect(app(McpToolRegistry::class)->all())->where('module', 'competition')->keyBy('route');

    expect($tools->keys()->sort()->values()->all())->toBe(collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.competition.'))
        ->sort()->values()->all())
        ->and($tools)->toHaveCount(12)
        ->and($tools->pluck('name')->implode(','))->not->toMatch('/result|bracket|call_to_play|entrant|start|finish|stage|pause/');
});

it('marks every update, publish, unpublish, cancel and prize save as destructive, and no read as personal data', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'competition')->keyBy('name');

    expect($specs->filter->destructive->keys()->sort()->values()->all())->toBe([
        'cancel_competition', 'publish_competition', 'replace_competition_prizes', 'unpublish_competition', 'update_competition', 'update_competition_discipline',
    ])->and($specs->filter->personalData)->toHaveCount(0)
        ->and($specs['cancel_competition']->description)->toContain('ticket locks', 'nobody is mailed', 'Agenda strikes it')
        ->and($specs['replace_competition_prizes']->description)->toContain('not in the list are removed')
        ->and($specs['create_competition']->destructive)->toBeFalse();
});

it('keeps the competition tool descriptions short', function (): void {
    foreach (collect(app(McpToolRegistry::class)->all())->where('module', 'competition') as $spec) {
        expect(strlen($spec->title.' '.$spec->description))->toBeLessThan(400, $spec->name);
    }
});

it('creates, publishes and cancels through the tools as the person, and audits the call with the client', function (): void {
    [$user, , $eventId, $discipline] = competitionMcpWorld();

    [$isError, $created] = competitionMcpCall('create_competition', ['brand' => 'sxlan', ...competitionApiBody($eventId, $discipline->getKey())]);
    expect($isError)->toBeFalse()->and($created['data']['status'])->toBe('draft');
    $id = $created['data']['id'];

    [, $dry] = competitionMcpCall('publish_competition', ['brand' => 'sxlan', 'competition' => $id, 'dryRun' => true]);
    expect($dry['data']['status'])->toBe('published')->and(Competition::withoutBrandScope()->sole()->status)->toBe(CompetitionStatus::Draft);

    expect(competitionMcpCall('publish_competition', ['brand' => 'sxlan', 'competition' => $id])[0])->toBeFalse();
    [$isError, $cancelled] = competitionMcpCall('cancel_competition', ['brand' => 'sxlan', 'competition' => $id]);
    expect($isError)->toBeFalse()->and($cancelled['data']['status'])->toBe('cancelled');

    [$isError, $refused] = competitionMcpCall('publish_competition', ['brand' => 'sxlan', 'competition' => $id]);
    expect($isError)->toBeTrue()->and(json_encode($refused))->toContain('cancelled; it cannot be published');

    $cancelEntry = AuditLogEntry::query()->where('action', 'competition.cancelled')->sole();
    expect($cancelEntry->actor_user_id)->toBe((string) $user->getKey())
        ->and($cancelEntry->context)->toMatchArray(['via' => 'mcp', 'via_id' => 'client-1'])
        ->and(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->count())->toBeGreaterThanOrEqual(4);
});

it('writes nothing for a person without the capability', function (): void {
    [, , $eventId, $discipline] = competitionMcpWorld(['competition.view-competitions']);

    [$isError, $data] = competitionMcpCall('create_competition', ['brand' => 'sxlan', ...competitionApiBody($eventId, $discipline->getKey())]);

    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')
        ->and(Competition::withoutBrandScope()->count())->toBe(0);
});

it('lists the tools only to a person whose role allows them, and only for a brand that runs the module', function (): void {
    [$operator] = mcpPersonFor(['competition.view-competitions']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $names = fn (): array => collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();

    // Module off for every brand: nothing of it is shown.
    expect($names())->not->toContain('list_competitions', 'create_competition');

    competitionMcpModulesOn($brand, ['competition']);
    // A viewer sees the reads, not the writes, and not the discipline pages (`manage-disciplines`).
    expect($names())->toContain('list_competitions', 'get_competition', 'get_competition_prizes')
        ->not->toContain('create_competition', 'publish_competition', 'cancel_competition', 'replace_competition_prizes', 'list_competition_disciplines', 'create_competition_discipline');
});

it('shows the writing tools to the organizer role and the discipline tools to the discipline role', function (): void {
    [$operator] = mcpPersonFor(['competition.view-competitions', 'competition.manage-competitions']);
    competitionMcpModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]), ['competition']);

    $names = collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

    expect($names)->toContain('create_competition', 'update_competition', 'publish_competition', 'unpublish_competition', 'cancel_competition', 'replace_competition_prizes')
        ->not->toContain('create_competition_discipline');
});

it('lists no competition tool to a person who holds a different role', function (): void {
    [$operator] = mcpPersonFor(['faq.manage-entries']);
    competitionMcpModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    $names = collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

    expect(collect($names)->filter(fn (string $name): bool => str_contains($name, 'competition')))->toBeEmpty();
});
