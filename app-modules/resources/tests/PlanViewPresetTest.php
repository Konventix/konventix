<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\CreatePlanViewPreset;
use Konventix\Resources\Actions\DeletePlanViewPreset;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\RenamePlanViewPreset;
use Konventix\Resources\Data\PlanViewPresetRenameData;
use Konventix\Resources\Data\PlanViewPresetSaveData;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\Station;
use Konventix\Resources\Queries\PlanViewPresetsQuery;

/**
 * F3b (D-RES-03): named views of a plan, saved ad hoc from the organiser's
 * plan view. Saving needs `view-resources`; the author renames and deletes
 * their own, a holder of `manage-plans` anybody's; every row is bounded by
 * the console scope; the plan document and its export never see a view.
 * Helpers are prefixed `planPreset`.
 */
const PLAN_PRESET_VIEWER = ['platform.access-admin', 'resources.view-resources'];

/**
 * A published plan with one station.
 *
 * @return array{0: Plan, 1: Station}
 */
function planPresetScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand);
    $plan = Plan::factory()->create(['brand_id' => $brand->getKey(), 'event_id' => $eventId, 'name' => 'Hall A']);
    seatingSave($plan, seatingDocument([seatingStation('Stage', ['rotation' => 180])]));
    app(PublishPlan::class)->handle($plan);

    return [$plan, Station::withoutBrandScope()->where('plan_id', $plan->getKey())->sole()];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function planPresetBody(array $overrides = []): array
{
    return array_replace(['name' => 'Stage', 'quarterTurns' => 2, 'panX' => 20000, 'panY' => 12000, 'zoom' => 1.5, 'stationId' => null], $overrides);
}

function planPresetUrl(Plan $plan): string
{
    return "http://admin.seating.test/admin/seating/plans/{$plan->getKey()}/views";
}

function planPresetItemUrl(PlanViewPreset $preset): string
{
    return "http://admin.seating.test/admin/seating/views/{$preset->getKey()}";
}

// --- saving -------------------------------------------------------------------

it('saves a view with view-resources and stamps the brand, the plan and the author', function (): void {
    $brand = $this->withBrand();
    [$plan, $station] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);

    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody(['stationId' => $station->getKey(), 'zoom' => 2]))
        ->assertCreated()
        ->assertJsonPath('name', 'Stage')
        ->assertJsonPath('planId', $plan->getKey())
        ->assertJsonPath('quarterTurns', 2)
        ->assertJsonPath('panX', 20000)
        ->assertJsonPath('panY', 12000)
        ->assertJsonPath('zoom', 2)
        ->assertJsonPath('stationId', $station->getKey())
        ->assertJsonPath('mine', true);

    $preset = PlanViewPreset::withoutBrandScope()->sole();

    expect($preset->brand_id)->toBe($brand->getKey())
        ->and($preset->plan_id)->toBe($plan->getKey())
        ->and($preset->created_by)->toBe($viewer->getKey())
        ->and($preset->quarter_turns)->toBe(2);
});

it('leaves the plan document, its version and its export untouched', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    $before = app(ExportPlan::class)->handle($plan->refresh());
    $version = $plan->version;

    $this->actingAs($viewer)->postJson(planPresetUrl($plan), planPresetBody())->assertCreated();

    expect($plan->refresh()->version)->toBe($version)
        ->and(app(ExportPlan::class)->handle($plan))->toBe($before);
});

it('refuses a view without view-resources, before validating the body', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    $this->actingAs($planner)->postJson(planPresetUrl($plan), [])->assertForbidden();

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

it('validates the body', function (array $overrides, string $field): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);

    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name over 80 characters' => [['name' => str_repeat('a', 81)], 'name'],
    'a fifth quarter turn' => [['quarterTurns' => 4], 'quarterTurns'],
    'a negative quarter turn' => [['quarterTurns' => -1], 'quarterTurns'],
    'a pan far outside any plan' => [['panX' => 5_000_000], 'panX'],
    'no zoom' => [['zoom' => 0], 'zoom'],
    'a zoom above any scene' => [['zoom' => 500], 'zoom'],
    'a station that is no ulid' => [['stationId' => 'stage'], 'stationId'],
]);

it('refuses a second view of the same name on the plan, without regard to case', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    PlanViewPreset::factory()->forPlan($plan)->create(['name' => 'Stage']);

    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody(['name' => 'STAGE']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(1);
});

it('lets two plans each have a view of the same name', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    $other = seatingPlan(seatingEventWindow($brand), ['name' => 'Hall B']);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    PlanViewPreset::factory()->forPlan($other)->create(['name' => 'Stage']);

    $this->actingAs($viewer)->postJson(planPresetUrl($plan), planPresetBody())->assertCreated();

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(2);
});

it('refuses a station that is not on the plan', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [$otherPlan, $foreignStation] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);

    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody(['stationId' => $foreignStation->getKey()]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('stationId');
    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody(['stationId' => (string) Str::ulid()]))
        ->assertUnprocessable();

    expect($otherPlan->getKey())->not->toBe($plan->getKey())
        ->and(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

it('caps the views of a plan', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    PlanViewPreset::factory()->forPlan($plan)->count(CreatePlanViewPreset::MAX_PER_PLAN)->create();

    $this->actingAs($viewer)
        ->postJson(planPresetUrl($plan), planPresetBody(['name' => 'One too many']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(CreatePlanViewPreset::MAX_PER_PLAN);
});

it('answers 404 to a brand user who saves a view on a sibling brand\'s plan', function (): void {
    $this->withBrand();
    [$operator] = seatingOperator(PLAN_PRESET_VIEWER);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-b']);
    [$theirs] = planPresetScene($b);
    $user = brandConsoleUser($a, PLAN_PRESET_VIEWER);
    resourcesConsoleSignIn($operator, $user, $a->getKey());

    $this->actingAs($user)->postJson(planPresetUrl($theirs), planPresetBody())->assertNotFound();

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

// --- renaming and deleting ----------------------------------------------------

it('lets the author rename and delete their own view', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    $preset = PlanViewPreset::factory()->forPlan($plan)->by($viewer->getKey())->create(['name' => 'Stage']);

    $this->actingAs($viewer)
        ->putJson(planPresetItemUrl($preset), ['name' => 'Main stage'])
        ->assertOk()
        ->assertJsonPath('name', 'Main stage')
        ->assertJsonPath('mine', true);

    expect($preset->refresh()->name)->toBe('Main stage');

    $this->actingAs($viewer)->deleteJson(planPresetItemUrl($preset))->assertNoContent();

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

it('keeps a colleague with only view-resources from changing somebody else\'s view', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [$operator, $author] = seatingOperator(PLAN_PRESET_VIEWER);
    $colleague = seatingOperatorUser($operator, PLAN_PRESET_VIEWER);
    $preset = PlanViewPreset::factory()->forPlan($plan)->by($author->getKey())->create(['name' => 'Stage']);

    $this->actingAs($colleague)->putJson(planPresetItemUrl($preset), ['name' => 'Mine now'])->assertForbidden();
    $this->actingAs($colleague)->deleteJson(planPresetItemUrl($preset))->assertForbidden();

    expect($preset->refresh()->name)->toBe('Stage');
});

it('lets a holder of manage-plans rename and delete anybody\'s view, an erased author\'s included', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [$operator, $author] = seatingOperator(PLAN_PRESET_VIEWER);
    $planner = seatingOperatorUser($operator, [...PLAN_PRESET_VIEWER, 'resources.manage-plans']);
    $theirs = PlanViewPreset::factory()->forPlan($plan)->by($author->getKey())->create(['name' => 'Stage']);
    $orphan = PlanViewPreset::factory()->forPlan($plan)->create(['name' => 'Entrance', 'created_by' => null]);

    $this->actingAs($planner)->putJson(planPresetItemUrl($theirs), ['name' => 'Renamed'])->assertOk();
    $this->actingAs($planner)->deleteJson(planPresetItemUrl($theirs))->assertNoContent();
    $this->actingAs($planner)->deleteJson(planPresetItemUrl($orphan))->assertNoContent();

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

it('leaves an erased author\'s view to manage-plans alone', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    $orphan = PlanViewPreset::factory()->forPlan($plan)->create(['name' => 'Entrance', 'created_by' => null]);

    $this->actingAs($viewer)->deleteJson(planPresetItemUrl($orphan))->assertForbidden();

    expect(PlanViewPreset::withoutBrandScope()->whereKey($orphan->getKey())->exists())->toBeTrue();
});

it('refuses a rename to a name the plan already has', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    PlanViewPreset::factory()->forPlan($plan)->by($viewer->getKey())->create(['name' => 'Stage']);
    $other = PlanViewPreset::factory()->forPlan($plan)->by($viewer->getKey())->create(['name' => 'Entrance']);

    $this->actingAs($viewer)
        ->putJson(planPresetItemUrl($other), ['name' => 'stage'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    // Changing only the case of its own name is a rename, not a clash.
    $this->actingAs($viewer)->putJson(planPresetItemUrl($other), ['name' => 'ENTRANCE'])->assertOk();
    expect($other->refresh()->name)->toBe('ENTRANCE');
});

it('answers 404 to a view outside the console scope and 403 without view-resources', function (): void {
    $this->withBrand();
    [$operator, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-c']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-d']);
    [$theirs] = planPresetScene($b);
    $preset = PlanViewPreset::factory()->forPlan($theirs)->create();
    $user = brandConsoleUser($a, PLAN_PRESET_VIEWER);
    $planner = seatingOperatorUser($operator, ['platform.access-admin', 'resources.manage-plans']);

    resourcesConsoleSignIn($operator, $user, $a->getKey());
    $this->actingAs($user)->putJson(planPresetItemUrl($preset), ['name' => 'Leak'])->assertNotFound();
    $this->actingAs($user)->deleteJson(planPresetItemUrl($preset))->assertNotFound();

    $this->actingAs($planner)->deleteJson(planPresetItemUrl($preset))->assertForbidden();

    expect($preset->refresh()->name)->not->toBe('Leak')
        ->and($viewer->getKey())->not->toBeNull();
});

// --- the page and the Query ----------------------------------------------------

it('lists a plan\'s views for everybody who may view it, marking the viewer\'s own', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    [$operator, $author] = seatingOperator(PLAN_PRESET_VIEWER);
    $colleague = seatingOperatorUser($operator, PLAN_PRESET_VIEWER);
    PlanViewPreset::factory()->forPlan($plan)->by($author->getKey())->create(['name' => 'Stage', 'quarter_turns' => 2, 'created_at' => now()->subMinute()]);
    PlanViewPreset::factory()->forPlan($plan)->by($colleague->getKey())->create(['name' => 'Entrance']);

    foreach ([[$author, [true, false]], [$colleague, [false, true]]] as [$user, $mine]) {
        $this->actingAs($user)
            ->get("http://admin.seating.test/admin/events/{$plan->event_id}/seating/plan")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('view.presets', 2)
                ->where('view.presets.0.name', 'Stage')
                ->where('view.presets.0.quarterTurns', 2)
                ->where('view.presets.0.mine', $mine[0])
                ->where('view.presets.1.name', 'Entrance')
                ->where('view.presets.1.mine', $mine[1]));
    }
});

it('narrows PlanViewPresetsQuery to the console scope and refuses it without view-resources', function (): void {
    $this->withBrand();
    [$operator, $viewer] = seatingOperator(PLAN_PRESET_VIEWER);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-e']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-f']);
    [$mine] = planPresetScene($a);
    [$theirs] = planPresetScene($b);
    PlanViewPreset::factory()->forPlan($mine)->create(['name' => 'Mine']);
    PlanViewPreset::factory()->forPlan($theirs)->create(['name' => 'Theirs']);
    $user = brandConsoleUser($a, PLAN_PRESET_VIEWER);
    resourcesConsoleSignIn($operator, $user, $a->getKey());

    $names = app(ActionDispatcher::class)->query(PlanViewPresetsQuery::class, [$a->getKey(), $b->getKey()])->pluck('name')->all();

    expect($names)->toBe(['Mine']);

    $planner = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $planner, $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->query(PlanViewPresetsQuery::class, [$a->getKey()]))->toThrow(AuthorizationDenied::class)
        ->and($viewer->getKey())->not->toBeNull();
});

// --- the three Actions through the dispatcher -----------------------------------

it('refuses each Action without view-resources, audited and logged', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    $preset = PlanViewPreset::factory()->forPlan($plan)->create();

    resourcesAssertDenied(CreatePlanViewPreset::class, $plan, new PlanViewPresetSaveData('Stage', 0, 0, 0, 1.0), null);
    resourcesAssertDenied(RenamePlanViewPreset::class, $preset, new PlanViewPresetRenameData('Renamed'));
    resourcesAssertDenied(DeletePlanViewPreset::class, $preset);

    expect($preset->refresh()->name)->not->toBe('Renamed')
        ->and(PlanViewPreset::withoutBrandScope()->count())->toBe(1);
});

it('lets a system actor pass the row rule without a console scope', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('resources:test'));

    $preset = $dispatcher->dispatch(CreatePlanViewPreset::class, $plan, new PlanViewPresetSaveData('Stage', 1, 100, 200, 1.0), null);
    $dispatcher->dispatch(RenamePlanViewPreset::class, $preset, new PlanViewPresetRenameData('Entrance'));

    expect($preset->refresh()->name)->toBe('Entrance')
        ->and($preset->created_by)->toBeNull();

    $dispatcher->dispatch(DeletePlanViewPreset::class, $preset);

    expect(PlanViewPreset::withoutBrandScope()->count())->toBe(0);
});

it('finds no view of another brand through the Action\'s row rule', function (): void {
    $this->withBrand();
    [$operator] = seatingOperator(PLAN_PRESET_VIEWER);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-g']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'pp-h']);
    [$theirs] = planPresetScene($b);
    $preset = PlanViewPreset::factory()->forPlan($theirs)->create();
    $user = brandConsoleUser($a, [...PLAN_PRESET_VIEWER, 'resources.manage-plans']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(DeletePlanViewPreset::class, $preset))->toThrow(ModelNotFoundException::class);
});

// --- erasure --------------------------------------------------------------------

it('exports the views a person saved and nulls the author on erasure, keeping the view', function (): void {
    $brand = $this->withBrand();
    [$plan] = planPresetScene($brand);
    $author = User::factory()->create();
    $preset = PlanViewPreset::factory()->forPlan($plan)->by($author->getKey())->create(['name' => 'Stage']);
    PlanViewPreset::factory()->forPlan($plan)->create(['name' => 'Somebody else\'s', 'created_by' => (string) Str::ulid()]);
    $subject = SubjectRef::forUser($author->getKey());

    $export = (new ResourcesGdprHandler)->exportFor($subject);

    expect($export['plan_views'])->toHaveCount(1)
        ->and($export['plan_views'][0]['name'])->toBe('Stage')
        ->and($export['plan_views'][0]['plan'])->toBe('Hall A');

    (new ResourcesGdprHandler)->delete($subject, DeletionMode::Anonymize);

    expect($preset->refresh()->created_by)->toBeNull()
        ->and($preset->name)->toBe('Stage');
});
