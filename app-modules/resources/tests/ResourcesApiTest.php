<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\ImportPlanDocument;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceType;

function apiSeatingSetup(array $permissions): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return [$operator, $brand, seatingEvent($brand), $secret];
}

function apiCategoryBody(string $slug, array $overrides = []): array
{
    return array_replace(['name' => $slug, 'slug' => $slug, 'mode' => 'unit', 'holdMinutes' => 0, 'description' => null,
        'token' => 'chart-1', 'symbol' => null, 'sortOrder' => 0, 'defaultShape' => null], $overrides);
}

function apiExampleDocument(): array
{
    return json_decode((string) file_get_contents(base_path('app-modules/resources/database/seeders/plans/example-160.json')), true);
}

it('creates categories by slug, updates on a repeat and lists them', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types', 'resources.view-resources']);
    $url = apiUrl("brands/sxlan/events/{$event}/resource-types");

    $this->postJson($url, apiCategoryBody('normal'), apiHeaders($secret))->assertStatus(201)->assertJsonPath('data.slug', 'normal');
    $this->postJson($url, apiCategoryBody('normal', ['name' => 'Normal seat']), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.name', 'Normal seat');

    expect(ResourceType::withoutGlobalScopes()->where('slug', 'normal')->count())->toBe(1);
    $this->getJson($url, apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.0.slug', 'normal')->assertJsonPath('data.0.mode', 'unit')->assertJsonCount(1, 'data');
});

it('requires the view capability to list categories', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types']);

    $this->getJson(apiUrl("brands/sxlan/events/{$event}/resource-types"), apiHeaders($secret))->assertForbidden();
});

it('imports a plan mapping every source category, then publishes and exports it', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types', 'resources.manage-plans', 'resources.view-resources']);
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/resource-types"), apiCategoryBody('normal'), apiHeaders($secret))->assertStatus(201);
    $document = apiExampleDocument();
    $source = collect($document['elements'])->pluck('resourceTypeId')->filter()->unique()->values();
    expect($source)->not->toBeEmpty();

    $planId = $this->postJson(apiUrl("brands/sxlan/events/{$event}/plans"), [
        'name' => 'Mensa', 'document' => $document, 'categoryMap' => $source->mapWithKeys(fn ($id) => [$id => 'normal'])->all(),
    ], apiHeaders($secret))->assertStatus(201)->assertJsonPath('data.publishedAt', null)->json('data.id');

    expect(Plan::withoutGlobalScopes()->where('name', 'Mensa')->sole()->published_at)->toBeNull()
        ->and(Resource::withoutGlobalScopes()->count())->toBeGreaterThan(0);
    $normal = ResourceType::withoutGlobalScopes()->where('slug', 'normal')->sole();
    expect(Resource::withoutGlobalScopes()->where('resource_type_id', '!=', $normal->id)->count())->toBe(0);

    $this->postJson(apiUrl("brands/sxlan/plans/{$planId}:publish"), [], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.id', $planId)->assertJsonPath('data.publishedAt', fn ($v) => $v !== null);
    expect(Resource::withoutGlobalScopes()->where('is_published', false)->count())->toBe(0);

    $export = $this->getJson(apiUrl("brands/sxlan/plans/{$planId}/document"), apiHeaders($secret))->assertOk();
    expect($export->json('schema'))->toBe('konventix.plan/v1')
        ->and(collect($export->json('elements'))->pluck('resourceTypeId')->filter()->unique()->values()->all())->toBe([$normal->id]);
});

it('refuses a plan whose categories are not all mapped', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-plans']);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/plans"), ['name' => 'Mensa', 'document' => apiExampleDocument(), 'categoryMap' => []], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(Plan::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a categoryMap slug that does not exist for the event and names it', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-plans']);
    $source = collect(apiExampleDocument()['elements'])->pluck('resourceTypeId')->filter()->unique()->first();

    $response = $this->postJson(apiUrl("brands/sxlan/events/{$event}/plans"), [
        'name' => 'Mensa', 'document' => apiExampleDocument(), 'categoryMap' => [$source => 'ghost'],
    ], apiHeaders($secret))->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(json_encode($response->json()))->toContain('ghost');
    expect(Plan::withoutGlobalScopes()->count())->toBe(0);
});

it('rolls the plan back when the document is refused', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types', 'resources.manage-plans']);
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/resource-types"), apiCategoryBody('normal'), apiHeaders($secret))->assertStatus(201);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/plans"), ['name' => 'Broken', 'document' => ['schema' => 'nope', 'elements' => [['kind' => 'zzz']]], 'categoryMap' => []], apiHeaders($secret))
        ->assertStatus(422);
    expect(Plan::withoutGlobalScopes()->count())->toBe(0);
});

it('404s an event or plan of another brand', function (): void {
    [$operator, $brand, $event, $secret] = apiSeatingSetup(['resources.manage-resource-types', 'resources.manage-plans', 'resources.view-resources']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    $foreignEvent = seatingEvent($other);
    $foreignPlan = Plan::factory()->create(['brand_id' => $other->id, 'event_id' => $foreignEvent]);

    $this->postJson(apiUrl("brands/sxlan/events/{$foreignEvent}/resource-types"), apiCategoryBody('normal'), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl("brands/sxlan/events/{$foreignEvent}/resource-types"), apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/events/{$foreignEvent}/plans"), ['name' => 'X', 'document' => apiExampleDocument(), 'categoryMap' => []], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/plans/{$foreignPlan->id}:publish"), [], apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl("brands/sxlan/plans/{$foreignPlan->id}/document"), apiHeaders($secret))->assertNotFound();
    expect($foreignPlan->refresh()->published_at)->toBeNull();
});

it('forbids a token without the capability', function (): void {
    [, $brand, $event, $secret] = apiSeatingSetup(['resources.view-resources']);
    $plan = Plan::factory()->create(['brand_id' => $brand->id, 'event_id' => $event]);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/resource-types"), apiCategoryBody('normal'), apiHeaders($secret))->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/plans/{$plan->id}:publish"), [], apiHeaders($secret))->assertForbidden();
    expect($plan->refresh()->published_at)->toBeNull();
});

it('dry-runs a category write without keeping it', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types']);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/resource-types?dryRun=true"), apiCategoryBody('normal'), apiHeaders($secret))->assertStatus(201);
    expect(ResourceType::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a dry run of a plan import', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-plans']);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/plans?dryRun=true"), ['name' => 'Mensa', 'document' => apiExampleDocument(), 'categoryMap' => []], apiHeaders($secret))
        ->assertStatus(400);
    expect(Plan::withoutGlobalScopes()->count())->toBe(0);
});

it('does not mark the plan import dry-run safe', function (): void {
    expect(ImportPlanDocument::class)->not->toImplement(DryRunSafe::class);
});

it('answers a concurrent duplicate slug with a 409 problem, not a 500', function (): void {
    [, , $event, $secret] = apiSeatingSetup(['resources.manage-resource-types']);
    $this->app->bind(CreateResourceType::class, fn () => new class
    {
        public function handle(string $brandId, ResourceTypeData $data): never
        {
            throw new UniqueConstraintViolationException('pgsql', 'insert into resource_types', [], new Exception('duplicate key'));
        }
    });

    $response = $this->postJson(apiUrl("brands/sxlan/events/{$event}/resource-types"), apiCategoryBody('normal'), apiHeaders($secret))
        ->assertStatus(409);

    expect($response->json('code'))->toBe('http_409')
        ->and($response->json('status'))->toBe(409);
});
