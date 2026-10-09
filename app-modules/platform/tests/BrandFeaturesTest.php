<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0047: a brand feature is a Pennant flag with no module behind it —
 * Commerce is Core and cannot be switched off, so the waiting room opts
 * in per brand through `commerce:waiting-room` (the shop did through
 * `commerce:shop` until ADR-0080). `BrandFeatureRegistry` is the machinery's own answer to "what
 * features exist"; the four module-activation enforcement points (routes,
 * navigation, slots) gain the same filter, keyed by feature instead of
 * module.
 */
function brandFeaturesOperator(array $permissions = [
    'platform.access-admin',
    'platform.view-brands',
    'platform.manage-module-activation',
]): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.brandfeatures.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Feature Editor',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

beforeEach(function (): void {
    // A feature of this test's own: the mechanism (route alias, navigation
    // and slot filters) is Platform's and must not depend on any module's
    // feature list (ADR-0080 retired the one these tests used to borrow).
    Feature::define('platform-test:probe', fn (): bool => false);
});

it("lists Commerce's waiting room with its label", function (): void {
    $features = collect(app(BrandFeatureRegistry::class)->all());

    expect($features->pluck('name')->all())->toContain('commerce:waiting-room')
        ->and($features->pluck('name')->all())->not->toContain('commerce:shop')
        ->and($features->firstWhere('name', 'commerce:waiting-room')->label)->toBe('Waiting room');
});

it('activates a feature for one brand only and ignores an unknown name', function (): void {
    [, $admin] = brandFeaturesOperator();

    $brand = Brand::factory()->create(['slug' => 'feat-a']);
    $otherBrand = Brand::factory()->create(['slug' => 'feat-b']);

    $this->actingAs($admin)
        ->put("http://admin.brandfeatures.test/admin/brands/{$brand->getKey()}/features", [
            'features' => [
                'commerce:waiting-room' => true,
                'made:up' => true,
            ],
        ])
        ->assertRedirect();

    expect(Feature::for($brand)->active('commerce:waiting-room'))->toBeTrue()
        ->and(Feature::for($otherBrand)->active('commerce:waiting-room'))->toBeFalse();

    // Switching off again deactivates.
    $this->actingAs($admin)
        ->put("http://admin.brandfeatures.test/admin/brands/{$brand->getKey()}/features", [
            'features' => ['commerce:waiting-room' => false],
        ])
        ->assertRedirect();

    expect(Feature::for($brand)->active('commerce:waiting-room'))->toBeFalse();
});

it('requires the module-activation capability for the features endpoint', function (): void {
    [, $admin] = brandFeaturesOperator(permissions: [
        'platform.access-admin',
        'platform.view-brands',
    ]);

    $brand = Brand::factory()->create(['slug' => 'feat-no-perm']);

    $this->actingAs($admin)
        ->put("http://admin.brandfeatures.test/admin/brands/{$brand->getKey()}/features", [
            'features' => ['commerce:waiting-room' => true],
        ])
        ->assertForbidden();
});

it('404s a route behind an inactive brand feature and 200s once active', function (): void {
    $brand = Brand::factory()->create()->refresh();
    $brand->domains()->create(['host' => 'feature-gate.test', 'is_primary' => true]);

    Route::middleware(['web', 'ensure-feature:platform-test:probe'])
        ->get('/feature-probe', fn (): string => 'ok');

    $this->get('http://feature-gate.test/feature-probe')->assertNotFound();

    Feature::for($brand)->activate('platform-test:probe');

    $this->get('http://feature-gate.test/feature-probe')->assertOk()->assertSee('ok');
});

it('hides a navigation item behind an inactive brand feature', function (): void {
    $brand = $this->withBrand();

    $registry = app(NavigationRegistry::class);
    $registry->add(new NavigationItem(
        module: 'commerce',
        label: 'Shop',
        url: '/shop',
        feature: 'platform-test:probe',
    ));

    expect($registry->visible()->pluck('label')->contains('Shop'))->toBeFalse();

    Feature::for($brand)->activate('platform-test:probe');

    expect($registry->visible()->pluck('label')->contains('Shop'))->toBeTrue();
});

it('skips a slot contribution behind an inactive brand feature', function (): void {
    $brand = $this->withBrand();

    $slots = app(SlotRegistry::class);
    $slots->add(
        slot: 'test.brand-feature.slot',
        module: 'commerce',
        component: 'ShopWidget',
        feature: 'platform-test:probe',
    );

    expect($slots->for('test.brand-feature.slot')->pluck('component')->all())->toBe([]);

    Feature::for($brand)->activate('platform-test:probe');

    expect($slots->for('test.brand-feature.slot')->pluck('component')->all())->toBe(['ShopWidget']);
});

/**
 * Regression: NavigationRegistry, SlotRegistry and ModuleGate are singletons
 * that outlive a single request under Octane, while BrandContext is scoped
 * and forgotten between requests. Resolving BrandContext once in a
 * constructor and holding onto it would pin the first request's brand into
 * the worker for its whole lifetime — every feature-gated entry would read
 * as belonging to whichever brand answered the worker's very first request.
 * `app()->forgetScopedInstances()` simulates that request boundary.
 */
it('resolves the brand fresh per call instead of pinning it across an Octane request boundary', function (): void {
    $brandA = Brand::factory()->create(['slug' => 'octane-a']);
    $brandB = Brand::factory()->create(['slug' => 'octane-b']);

    $this->withBrand($brandA);

    // Registries constructed once, as the singletons they are — held across
    // the simulated request boundary below, exactly as an Octane worker
    // would hold them.
    $navigation = app(NavigationRegistry::class);
    $navigation->add(new NavigationItem(
        module: 'commerce',
        label: 'Shop',
        url: '/shop',
        feature: 'platform-test:probe',
    ));

    expect($navigation->visible()->pluck('label')->contains('Shop'))->toBeFalse();

    // The Octane request boundary: the scoped BrandContext is forgotten: a
    // fresh one is bound for the next request, which resolves brand B.
    app()->forgetScopedInstances();
    $this->withBrand($brandB);

    $this->activateFeature('platform-test:probe', $brandB);
    $this->activateModule('competition', $brandB);

    expect($navigation->visible()->pluck('label')->contains('Shop'))->toBeTrue()
        ->and(app(ModuleGate::class)->isActive('competition'))->toBeTrue();
});

it('renders the edit page with feature state', function (): void {
    [, $admin] = brandFeaturesOperator();

    $brand = Brand::factory()->create(['slug' => 'feat-edit']);
    $brand->domains()->create(['host' => 'feat-edit.brandfeatures.test', 'is_primary' => true]);

    Feature::for($brand)->activate('commerce:waiting-room');

    $this->actingAs($admin)
        ->get("http://admin.brandfeatures.test/admin/brands/{$brand->getKey()}/edit")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $page->component('admin/brands/Edit')->has('features');

            $features = collect($page->toArray()['props']['features']);

            expect($features->firstWhere('name', 'commerce:waiting-room'))
                ->toMatchArray(['name' => 'commerce:waiting-room', 'label' => 'Waiting room', 'active' => true])
                ->and($features->firstWhere('name', 'commerce:shop'))->toBeNull();
        });
});
