<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandFeatures;
use Konventix\Platform\Actions\UpdateBrandMenu;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Actions\UpdateBrandStorageSettings;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Actions\UpdateOperatorSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Data\BrandMenuData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\BrandMenuQuery;
use Konventix\Platform\Queries\BrandsQuery;
use Konventix\Platform\Queries\FooterLinksQuery;
use Konventix\Platform\Queries\OperatorQuery;
use Konventix\Platform\Queries\StorageBrandsQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * Step-5 R64/R66: Platform's brand and operator settings authorize on their
 * Actions; the console entries name the Query of their page. A denial is
 * refused at the capability, before any argument is read, so the Data
 * arguments of the denial cases can be null.
 */
function platformSettingsNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

it('refuses each settings Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'create brand' => [CreateBrand::class, fn (): array => [instanceOperator(), null]],
    'update brand' => [UpdateBrand::class, fn (): array => [Brand::factory()->create(), null]],
    'modules' => [UpdateBrandModules::class, fn (): array => [Brand::factory()->create(), []]],
    'features' => [UpdateBrandFeatures::class, fn (): array => [Brand::factory()->create(), []]],
    'operator settings' => [UpdateOperatorSettings::class, fn (): array => [instanceOperator(), null]],
    'menu' => [UpdateBrandMenu::class, fn (): array => [instanceOperator(), null]],
    'storage' => [UpdateBrandStorageSettings::class, fn (): array => [(string) Brand::factory()->create()->getKey(), null]],
]);

it('refuses a brand user the operator\'s own footer', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'platform.manage-footer-links']);
    platformConsoleSignIn($operator, $user, $brand->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateFooterLinks::class, $operator, FooterLinksData::from(['brandId' => null, 'links' => []])))
        ->toThrow(AuthorizationDenied::class);
});

it('names the page Query of each settings entry and no permission', function (string $url, string $query): void {
    $entry = platformSettingsNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'brands' => ['/admin/brands', BrandsQuery::class],
    'menu' => ['/admin/menu', BrandMenuQuery::class],
    'storage' => ['/admin/storage-settings', StorageBrandsQuery::class],
    'operator' => ['/admin/settings/operator', OperatorQuery::class],
    'footer' => ['/admin/settings/footer', FooterLinksQuery::class],
]);

it('fails closed for a person whose console scope is unresolved', function (): void {
    $reader = new class
    {
        use NarrowsToConsoleScope;

        /** @return array{0: list<string>, 1: list<string>|null, 2: list<string>|null} */
        public function read(Actor $actor): array
        {
            return [$this->withinScope($actor, ['a']), $this->brandsToRead($actor, []), $this->brandsToRead($actor, ['a'])];
        }
    };
    $user = User::factory()->create();

    expect($reader->read(Actor::fromPrincipal($user)))->toBe([[], [], []])
        ->and($reader->read(Actor::system('test:scope')))->toBe([['a'], null, ['a']]);
});

it('reads only the console scope\'s menu items through BrandMenuQuery', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey()]);

    foreach ([$mine, $other] as $brand) {
        $item = BrandMenuItem::factory()->make(['label' => 'Item '.$brand->getKey()]);
        $item->brand_id = $brand->getKey();
        $item->save();
    }

    $user = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-brand-menu']);
    platformConsoleSignIn($operator, $user, $mine->getKey());

    expect(app(ActionDispatcher::class)->query(BrandMenuQuery::class)->pluck('brand_id')->all())->toBe([$mine->getKey()]);
});

it('refuses a brand user the operator settings and a menu of a brand out of reach', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-operator', 'platform.manage-brand-menu']);
    platformConsoleSignIn($operator, $user, $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(UpdateOperatorSettings::class, $operator, null))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(UpdateBrandMenu::class, $operator, BrandMenuData::from(['brandId' => $other->getKey(), 'items' => []])))
        ->toThrow(AuthorizationDenied::class);
});

it('answers 403 from the finder when manage-brands is held without view-brands', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.settingsauth.test'])->save();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'platform.manage-brands'] as $name) {
        Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Manage only', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'platform.manage-brands']);
    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    $this->actingAs($admin)
        ->put("http://admin.settingsauth.test/admin/brands/{$brand->getKey()}", ['name' => 'X', 'slug' => 'x-slug', 'currency' => 'EUR', 'hosts' => ['x.settingsauth.test']])
        ->assertForbidden();
});
