<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\UpdateResourceType;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\ResourceTypesAdminQuery;

/**
 * ADR-0015 for the category console (addendum §2.3, §5 #2, Task 5): the
 * console scope now bounds the list, the edit page and the update, the page
 * Query carries `manage-resource-types`, and the "Categories" entry names it.
 *
 * Helpers are prefixed `categoryAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * Two brands of the instance operator, each with a category.
 *
 * @return array{0: Brand, 1: Brand, 2: ResourceType, 3: ResourceType}
 */
function categoryAuthSiblings(string $operatorId): array
{
    $a = Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'ca-a']);
    $b = Brand::factory()->create(['operator_id' => $operatorId, 'slug' => 'ca-b']);
    $mine = ResourceType::factory()->forEvent(seatingEventWindow($a, 'Event A'))->create(['brand_id' => $a->getKey(), 'name' => 'Mine']);
    $theirs = ResourceType::factory()->forEvent(seatingEventWindow($b, 'Event B'))->create(['brand_id' => $b->getKey(), 'name' => 'Theirs']);

    return [$a, $b, $mine, $theirs];
}

it('lists a brand user only their own brand\'s categories (§5 #2)', function (): void {
    [$operator] = seatingOperator();
    [$a] = categoryAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-resource-types']);

    $this->actingAs($user)
        ->get('http://admin.seating.test/admin/resource-types')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Mine']));
});

it('answers 404 when a brand user opens or updates a sibling brand\'s category (§5 #2)', function (): void {
    [$operator] = seatingOperator();
    [$a, , , $theirs] = categoryAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-resource-types']);
    $host = 'http://admin.seating.test/admin/resource-types';

    $this->actingAs($user)->get("{$host}/{$theirs->getKey()}/edit")->assertNotFound();
    $this->actingAs($user)->put("{$host}/{$theirs->getKey()}", ['name' => 'Renamed'])->assertNotFound();

    expect($theirs->refresh()->name)->toBe('Theirs');
});

it('shows an operator user every brand\'s categories, as before', function (): void {
    [$operator, $admin] = seatingOperator();
    categoryAuthSiblings($operator->getKey());

    $this->actingAs($admin)
        ->get('http://admin.seating.test/admin/resource-types')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Mine', 'Theirs']));
});

it('refuses the category console to a role without manage-resource-types before validating a create', function (): void {
    $this->withBrand();
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)->get('http://admin.seating.test/admin/resource-types')->assertForbidden();
    $this->actingAs($viewer)->post('http://admin.seating.test/admin/resource-types', [])->assertForbidden();
});

it('applies the console-brand row rule to CreateResourceType and UpdateResourceType (addendum §2.2)', function (): void {
    [$operator] = seatingOperator();
    [$a, $b, $mine, $theirs] = categoryAuthSiblings($operator->getKey());
    $user = brandConsoleUser($a, ['platform.access-admin', 'resources.manage-resource-types']);
    resourcesConsoleSignIn($operator, $user, $a->getKey());
    $dispatcher = app(ActionDispatcher::class);

    // A brand outside the user's scope: refused before anything is written.
    expect(fn () => $dispatcher->dispatch(CreateResourceType::class, (string) $b->getKey(), ResourceTypeData::fromModel($theirs)))->toThrow(AuthorizationDenied::class);
    // A sibling's row never reaches `authorize()`: the dispatcher's brand guard answers it as not found.
    expect(fn () => $dispatcher->dispatch(UpdateResourceType::class, $theirs, ResourceTypeData::fromModel($theirs)))->toThrow(ModelNotFoundException::class);

    // The brand's own category passes the row rule.
    $updated = $dispatcher->dispatch(UpdateResourceType::class, $mine, ResourceTypeData::fromModel($mine));

    expect($updated->getKey())->toBe($mine->getKey())
        ->and(ResourceType::withoutBrandScope()->where('brand_id', $b->getKey())->count())->toBe(1);
});

it('refuses ResourceTypesAdminQuery without manage-resource-types, logged', function (): void {
    [$operator] = seatingOperator();
    [$a] = categoryAuthSiblings($operator->getKey());
    $viewer = brandConsoleUser($a, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $viewer, $a->getKey());
    Log::spy();

    expect(fn () => app(ActionDispatcher::class)->query(ResourceTypesAdminQuery::class, [$a->getKey()]))->toThrow(AuthorizationDenied::class);

    assertAuthorizationDeniedLogged(ResourceTypesAdminQuery::class);
});

it('names ResourceTypesAdminQuery on the "Categories" entry, visible with manage-resource-types and hidden without', function (): void {
    $this->withBrand();
    [$operator, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-resource-types']);
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
    $entry = collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'resources' && $item->url === '/admin/resource-types');

    expect($entry->query)->toBe(ResourceTypesAdminQuery::class)
        ->and($entry->permission)->toBeNull();

    resourcesConsoleSignIn($operator, $planner, resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeTrue();

    resourcesConsoleSignIn($operator, User::factory()->create(), resolveScope: false);
    expect(app(ActionDispatcher::class)->canQuery($entry->query))->toBeFalse();
});
