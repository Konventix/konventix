<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

function selectionUrl(): string
{
    return 'http://admin.op.test'.route('admin.selection.update', absolute: false);
}

it('refuses a brand user selecting a brand they hold no role on', function (): void {
    [$operator] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-b']);

    $this->actingAs(brandConsoleUser($a))
        ->from('http://admin.op.test/admin')
        ->put(selectionUrl(), ['brandId' => $b->getKey(), 'eventId' => null])
        ->assertSessionHasErrors('brandId');
});

it('refuses "all brands" for a brand user', function (): void {
    [$operator] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-all']);

    $this->actingAs(brandConsoleUser($a))
        ->from('http://admin.op.test/admin')
        ->put(selectionUrl(), ['brandId' => null, 'eventId' => null])
        ->assertSessionHasErrors('brandId');
});

it('still lets an operator user pick all brands', function (): void {
    [$operator, $admin] = operatorWithAdmin();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-op']);

    // Seed a brand pick so "all brands" has something to clear; the session
    // store's has() treats a null value as absent, hence exists() + get().
    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey()])
        ->from('http://admin.op.test/admin')
        ->put(selectionUrl(), ['brandId' => null, 'eventId' => null])
        ->assertSessionHasNoErrors();

    expect(session()->exists(ConsoleSelection::SESSION_BRAND))->toBeTrue()
        ->and(session()->get(ConsoleSelection::SESSION_BRAND))->toBeNull();
});

it('shares only the visible brands and the scope kind', function (): void {
    [$operator] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-vis-a', 'name' => 'Visible']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-vis-b', 'name' => 'Hidden']);

    $this->actingAs(brandConsoleUser($a))
        ->get('http://admin.op.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.kind', 'brand')
            ->where('admin.selection.allBrandsAllowed', false)
            ->where('admin.selection.brands', [['id' => $a->getKey(), 'name' => 'Visible']])
            ->where('counts', null));
});

it('shares an empty selection to a guest on the admin host', function (): void {
    operatorWithAdmin();

    $this->get('http://admin.op.test/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.kind', null)
            ->where('admin.selection.brands', []));
});

it('filters the console navigation by the brand user\'s brand roles', function (): void {
    [$operator] = operatorWithAdmin();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-nav']);

    // The shell props must be computed after ResolveConsoleScope pinned the
    // team id to the brand, or the brand role's capabilities never show.
    $this->actingAs(brandConsoleUser($brand, ['platform.access-admin', 'platform.view-static-pages']))
        ->get('http://admin.op.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.navigation', fn (Collection $items): bool => $items->contains(
                fn (array $item): bool => str_ends_with($item['url'], '/admin/pages'),
            )));
});

it('lists every held brand in the bar while the data reach stays on the selected one', function (): void {
    [$operator] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-held-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sel-held-b', 'name' => 'Beta']);
    $user = brandConsoleUser($a);
    brandConsoleUser($b, ['platform.access-admin'], $user);

    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => $a->getKey()])
        ->get('http://admin.op.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.brandId', $a->getKey())
            ->where('admin.selection.brands', [['id' => $a->getKey(), 'name' => 'Alpha'], ['id' => $b->getKey(), 'name' => 'Beta']]));

    $scope = app(ConsoleScope::class);
    expect($scope->heldBrandIds())->toBe([$a->getKey(), $b->getKey()])
        ->and($scope->brandIds())->toBe([$a->getKey()])
        ->and($scope->allows($b->getKey()))->toBeFalse()
        ->and($scope->brand($b->getKey()))->toBeNull()
        ->and($scope->brandNames())->toBe([$a->getKey() => 'Alpha'])
        ->and($scope->brandOptions())->toBe([['id' => $a->getKey(), 'name' => 'Alpha']]);
});
