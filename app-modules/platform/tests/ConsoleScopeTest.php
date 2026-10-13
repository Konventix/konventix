<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * #163 option A: brand-scoped roles resolve on the admin host. A console
 * user is an operator user (any operator-scope role) or a brand user
 * (brand-scope roles only), never both in one request (D-CON-02).
 */
function scopeBrands(): array
{
    [$operator, $admin] = operatorWithAdmin();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'scope-a', 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'scope-b', 'name' => 'Beta']);

    return [$operator, $admin, $a, $b];
}

it('lets a brand user open the dashboard', function (): void {
    [, , $a] = scopeBrands();
    $user = brandConsoleUser($a);

    $this->actingAs($user)
        ->get('http://admin.op.test/admin')
        ->assertOk()
        ->assertSessionHas(ConsoleSelection::SESSION_BRAND, $a->getKey());
});

it('403s a user with no role on this operator', function (): void {
    scopeBrands();

    $this->actingAs(User::factory()->create())
        ->get('http://admin.op.test/admin')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Forbidden')
            ->where('reason', 'no-role'));
});

it('renders the console 403 page for a missing capability', function (): void {
    [, , $a] = scopeBrands();

    $this->actingAs(brandConsoleUser($a))
        ->get('http://admin.op.test/admin/pages')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Forbidden')
            ->where('reason', 'capability'));
});

it('ignores roles on another operator\'s brands', function (): void {
    scopeBrands();
    // The factory reuses the first operator, so name a fresh one explicitly.
    $foreign = Brand::factory()->create(['slug' => 'scope-foreign', 'operator_id' => Operator::factory()]);

    $this->actingAs(brandConsoleUser($foreign))
        ->get('http://admin.op.test/admin')
        ->assertForbidden();
});

it('coerces a stale selection to a brand the user still holds', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a);

    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => $b->getKey()])
        ->get('http://admin.op.test/admin')
        ->assertOk()
        ->assertSessionHas(ConsoleSelection::SESSION_BRAND, $a->getKey());
});

it('resolves capabilities against the selected brand', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.view-static-pages']);
    brandConsoleUser($b, ['platform.access-admin'], $user);

    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => $b->getKey()])
        ->get('http://admin.op.test/admin/pages')
        ->assertForbidden();

    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => $a->getKey()])
        ->get('http://admin.op.test/admin/pages')
        ->assertOk();
});

it('an operator user keeps all brands even when the role was narrowed', function (): void {
    [$operator, $admin, $a, $b] = scopeBrands();
    Role::query()->where('brand_id', $operator->getKey())->firstOrFail()->forceFill(['customized_at' => now()])->save();

    $this->actingAs($admin)->get('http://admin.op.test/admin')->assertOk();

    $scope = app(ConsoleScope::class);
    expect($scope->isOperatorUser())->toBeTrue()
        ->and($scope->allBrandsAllowed())->toBeTrue()
        ->and($scope->brandIds())->toContain($a->getKey(), $b->getKey());
});

it('describes a brand user\'s scope', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a);

    $this->actingAs($user)->get('http://admin.op.test/admin')->assertOk();

    $scope = app(ConsoleScope::class);
    expect($scope->kind())->toBe(ConsoleScope::KIND_BRAND)
        ->and($scope->brandIds())->toBe([$a->getKey()])
        ->and($scope->allows($b->getKey()))->toBeFalse()
        ->and($scope->brandOptions())->toBe([['id' => $a->getKey(), 'name' => 'Alpha']])
        ->and($scope->brand($b->getKey()))->toBeNull();
});

it('reaches only the selected brand\'s data, not every held brand', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a, ['platform.access-admin', 'platform.view-static-pages', 'platform.manage-static-pages']);
    brandConsoleUser($b, ['platform.access-admin'], $user);
    StaticPage::factory()->create(['brand_id' => $a->getKey(), 'slug' => 'reach-a', 'title' => 'Alpha page']);
    $theirs = StaticPage::factory()->create(['brand_id' => $b->getKey(), 'slug' => 'reach-b', 'title' => 'Beta page']);

    $this->actingAs($user)->withSession([ConsoleSelection::SESSION_BRAND => $a->getKey()]);

    $this->get("http://admin.op.test/admin/pages?brand={$b->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pages.data', fn ($rows): bool => collect($rows)->pluck('title')->all() === ['Alpha page']));
    $this->get('http://admin.op.test/admin/pages?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pages.data', fn ($rows): bool => collect($rows)->pluck('title')->all() === ['Alpha page']));
    $this->get("http://admin.op.test/admin/pages/{$theirs->getKey()}/edit")->assertNotFound();
    $this->from('http://admin.op.test/admin/pages')
        ->post('http://admin.op.test/admin/pages', ['brandId' => $b->getKey(), 'title' => 'Leak', 'slug' => 'leak'])
        ->assertSessionHasErrors('brandId');

    $this->from('http://admin.op.test/admin')
        ->put('http://admin.op.test/admin/selection', ['brandId' => $b->getKey(), 'eventId' => null])
        ->assertSessionHasNoErrors();
    $this->get('http://admin.op.test/admin/pages')->assertForbidden();
});

it('coerces a fresh session to the first held brand with console entry', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a, ['platform.view-static-pages']);
    brandConsoleUser($b, ['platform.access-admin', 'platform.view-static-pages'], $user);

    $this->actingAs($user)
        ->get('http://admin.op.test/admin')
        ->assertOk()
        ->assertSessionHas(ConsoleSelection::SESSION_BRAND, $b->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.selection.brands', [['id' => $b->getKey(), 'name' => 'Beta']]));

    // Alpha has no console entry, so it is not a brand they may switch to.
    $this->from('http://admin.op.test/admin')
        ->put('http://admin.op.test/admin/selection', ['brandId' => $a->getKey(), 'eventId' => null])
        ->assertSessionHasErrors('brandId');
});

it('403s a brand user whose roles grant console entry nowhere', function (): void {
    [, , $a, $b] = scopeBrands();
    $user = brandConsoleUser($a, ['platform.view-static-pages']);
    brandConsoleUser($b, ['platform.view-static-pages'], $user);

    $this->actingAs($user)
        ->get('http://admin.op.test/admin')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Forbidden')
            ->where('reason', 'no-role'));
});

it('offers a user with no console role a log-out button instead of the dashboard link', function (): void {
    // Server-rendered: needs the SSR process (CI starts one). First full-page
    // GET of the test, so the SSR body is this page's (.ai/rules → tests).
    scopeBrands();

    $response = $this->actingAs(User::factory()->create())
        ->get('http://admin.op.test/admin')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/Forbidden'));

    // The props above are checked on every run; the markup needs SSR.
    $html = inertiaSsrHtmlOrSkip($response);

    expect($html)->toContain('data-test="forbidden-logout"')
        ->and($html)->not->toContain('Back to the dashboard');
});

it('treats a user with an operator-scope role and a brand role as an operator user', function (): void {
    [, $admin, $a, $b] = scopeBrands();
    brandConsoleUser($a, ['platform.access-admin'], $admin);

    $this->actingAs($admin)->get('http://admin.op.test/admin')->assertOk();

    $scope = app(ConsoleScope::class);
    expect($scope->kind())->toBe(ConsoleScope::KIND_OPERATOR)
        ->and($scope->allBrandsAllowed())->toBeTrue()
        ->and($scope->brandIds())->toContain($a->getKey(), $b->getKey())
        ->and($scope->allows($b->getKey()))->toBeTrue();
});

it('allows an operator-wide row (no brand) only for an operator user', function (): void {
    [, $admin, $a, $b] = scopeBrands();

    $this->actingAs($admin)->get('http://admin.op.test/admin')->assertOk();
    $scope = app(ConsoleScope::class);
    expect($scope->allowsRow(null))->toBeTrue()
        ->and($scope->allowsRow($b->getKey()))->toBeTrue();

    $this->actingAs(brandConsoleUser($a))->get('http://admin.op.test/admin')->assertOk();
    $scope = app(ConsoleScope::class);
    expect($scope->allowsRow(null))->toBeFalse()
        ->and($scope->allowsRow($a->getKey()))->toBeTrue()
        ->and($scope->allowsRow($b->getKey()))->toBeFalse();
});

it('names only the brands in reach: every brand for an operator user, the active one for a brand user', function (): void {
    [, $admin, $a, $b] = scopeBrands();

    $this->actingAs($admin)->get('http://admin.op.test/admin')->assertOk();
    expect(app(ConsoleScope::class)->brandNames())->toBe([$a->getKey() => 'Alpha', $b->getKey() => 'Beta']);

    $user = brandConsoleUser($a);
    brandConsoleUser($b, ['platform.access-admin'], $user);
    $this->actingAs($user)
        ->withSession([ConsoleSelection::SESSION_BRAND => $b->getKey()])
        ->get('http://admin.op.test/admin')
        ->assertOk();

    expect(app(ConsoleScope::class)->brandNames())->toBe([$b->getKey() => 'Beta']);
});

it('resolves a guest to the operator\'s brands without picking a kind', function (): void {
    [$operator, , $a, $b] = scopeBrands();

    $scope = new ConsoleScope;
    $scope->resolve($operator, null);

    expect($scope->kind())->toBeNull()
        ->and($scope->isResolved())->toBeFalse()
        ->and($scope->allBrandsAllowed())->toBeFalse()
        ->and($scope->brandIds())->toContain($a->getKey(), $b->getKey())
        ->and($scope->allows($a->getKey()))->toBeTrue()
        // Nobody to show a picker to.
        ->and($scope->brandOptions())->toBe([])
        ->and($scope->brandNames())->toBe([])
        ->and($scope->brands())->toBeEmpty();
});

it('reaches nothing before it was ever resolved', function (): void {
    [, , $a] = scopeBrands();

    $scope = new ConsoleScope;

    expect($scope->isResolved())->toBeFalse()
        ->and($scope->brandIds())->toBe([])
        ->and($scope->allows($a->getKey()))->toBeFalse()
        ->and($scope->allowsRow(null))->toBeFalse()
        ->and($scope->brand($a->getKey()))->toBeNull()
        ->and($scope->brandNames())->toBe([])
        ->and($scope->brandOptions())->toBe([])
        ->and($scope->heldBrandOptions())->toBe([]);
});

it('reads the operator\'s brands once for ids, names and options', function (): void {
    $operator = Operator::factory()->create();
    Brand::factory()->for($operator)->count(3)->create();
    $scope = app(ConsoleScope::class);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $scope->resolve($operator, null);
    $scope->brands();
    $scope->brandOptions();
    $scope->brandNames();
    $scope->heldBrandOptions();

    expect(count(array_filter($queries, fn (string $q): bool => str_contains($q, 'from "brands"'))))->toBe(1);
});
