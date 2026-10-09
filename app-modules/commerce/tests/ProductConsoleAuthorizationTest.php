<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Commerce\Actions\DeleteProduct;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Actions\UpdateWaitingRoomSettings;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\Queries\CommerceBrandSettingsQuery;
use Konventix\Commerce\Queries\ManagedProductsQuery;
use Konventix\Commerce\Queries\ProductsQuery;
use Konventix\Commerce\Queries\ProductVariantsQuery;
use Konventix\Commerce\Queries\WaitingRoomSettingsQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the product and brand-settings console (spec §3.1): one denial
 * and one allow per Action, the row rule (resolved console scope, brand of the
 * row), and the Queries. The console behaviour itself stays pinned by
 * ProductAdminTest, CommerceBrandSettingsTest and WaitingRoomTest. Helper
 * names are prefixed `productConsole*` (Pest helpers are process-global,
 * .ai/rules/tests.md).
 */
const PRODUCT_CONSOLE_PERMISSIONS = [
    'platform.access-admin',
    'commerce.view-products',
    'commerce.manage-products',
    'commerce.manage-settlement-account',
    'commerce.manage-brand-settings',
    'commerce.manage-waiting-room',
];

/**
 * Signs in `$admin` the way a console request leaves the process: the
 * operator's team id on the permission registrar and a resolved scope.
 */
function productConsoleActAs(Operator $operator, User $admin): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function productConsoleData(array $overrides = []): SaveProductData
{
    return SaveProductData::from(array_merge([
        'name' => 'Con Shirt',
        'slug' => 'con-shirt',
        'description' => null,
        'eventId' => null,
        'imageMediaId' => null,
        'taxClass' => 'standard',
        'unitAmountNet' => '19.00',
        'priceDisplay' => 'gross',
        'published' => false,
        'stockCapacity' => 5,
        'variants' => [],
    ], $overrides));
}

function productConsoleForeignBrand(): Brand
{
    return Brand::factory()->for(Operator::factory()->create())->create();
}

it('refuses SaveProduct without ManageProducts, audited, creating and updating nothing', function (): void {
    $brand = Brand::factory()->create();
    $product = productOf($brand, ['name' => 'Before', 'slug' => 'before']);

    commerceAssertDenied(SaveProduct::class, $brand, null, productConsoleData());
    commerceAssertDenied(SaveProduct::class, $brand, $product, productConsoleData(['name' => 'After']));

    expect(Product::withoutBrandScope()->count())->toBe(1)
        ->and($product->fresh()->name)->toBe('Before');
});

it('refuses DeleteProduct without ManageProducts, audited', function (): void {
    $product = productOf(Brand::factory()->create());

    commerceAssertDenied(DeleteProduct::class, $product);

    expect(Product::withoutBrandScope()->whereKey($product->getKey())->exists())->toBeTrue();
});

it('refuses UpdateCommerceBrandSettings without ManageSettlementAccount, audited', function (): void {
    $brand = Brand::factory()->create();

    commerceAssertDenied(UpdateCommerceBrandSettings::class, $brand, new CommerceBrandSettingsData(reversalRepaymentDays: 30));

    expect(CommerceBrandSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists())->toBeFalse();
});

it('refuses UpdateWaitingRoomSettings without ManageProducts, audited', function (): void {
    $brand = Brand::factory()->create();

    commerceAssertDenied(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 100, admissionTtlMinutes: 15));

    expect(WaitingRoomSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists())->toBeFalse();
});

it('lets a person with the capabilities save and delete products inside a resolved console scope', function (): void {
    [$operator, $admin] = commerceOperator(PRODUCT_CONSOLE_PERMISSIONS);
    $brand = Brand::factory()->for($operator)->create();
    productConsoleActAs($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    /** @var Product $created */
    $created = $dispatcher->dispatch(SaveProduct::class, $brand, null, productConsoleData());

    expect($created->brand_id)->toBe($brand->getKey())
        ->and(ProductVariant::withoutBrandScope()->where('product_id', $created->getKey())->count())->toBe(1);

    $dispatcher->dispatch(SaveProduct::class, $brand, $created, productConsoleData(['name' => 'Con Hoodie', 'stockCapacity' => 9]));

    expect($created->fresh()->name)->toBe('Con Hoodie');

    $dispatcher->dispatch(DeleteProduct::class, $created);

    expect(Product::withoutBrandScope()->whereKey($created->getKey())->exists())->toBeFalse();
});

it('lets a person with the capabilities update the brand settings inside a resolved console scope', function (): void {
    [$operator, $admin] = commerceOperator(PRODUCT_CONSOLE_PERMISSIONS);
    $brand = Brand::factory()->for($operator)->create();
    productConsoleActAs($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(UpdateCommerceBrandSettings::class, $brand, new CommerceBrandSettingsData(reversalRepaymentDays: 30));
    $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 100, admissionTtlMinutes: 15));

    expect(CommerceBrandSettings::forBrand($brand->getKey())->reversal_repayment_days)->toBe(30)
        ->and(WaitingRoomSettings::forBrand($brand->getKey())->admit_per_interval)->toBe(100);
});

it('refuses a person holding the capability while no console scope is resolved', function (): void {
    [$operator, $admin] = commerceOperator(PRODUCT_CONSOLE_PERMISSIONS);
    $brand = Brand::factory()->for($operator)->create();
    $product = productOf($brand);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    expect(fn () => app(ActionDispatcher::class)->dispatch(DeleteProduct::class, $product))->toThrow(AuthorizationDenied::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(100, 15)))->toThrow(AuthorizationDenied::class);

    expect(Product::withoutBrandScope()->whereKey($product->getKey())->exists())->toBeTrue()
        ->and(WaitingRoomSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists())->toBeFalse();
});

it('answers 404 (not found) for a brand outside the console scope, even for an operator user', function (): void {
    [$operator, $admin] = commerceOperator(PRODUCT_CONSOLE_PERMISSIONS);
    $foreign = productConsoleForeignBrand();
    $foreignProduct = productOf($foreign);
    productConsoleActAs($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(DeleteProduct::class, $foreignProduct))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(SaveProduct::class, $foreign, null, productConsoleData()))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(UpdateCommerceBrandSettings::class, $foreign, new CommerceBrandSettingsData(30)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $foreign, new WaitingRoomSettingsData(100, 15)))->toThrow(ModelNotFoundException::class);

    expect(Product::withoutBrandScope()->whereKey($foreignProduct->getKey())->exists())->toBeTrue();
});

it('keeps a brand user to the one brand they work in', function (): void {
    [$operator] = commerceOperator(PRODUCT_CONSOLE_PERMISSIONS);
    $mine = Brand::factory()->for($operator)->create();
    $sibling = Brand::factory()->for($operator)->create();
    $user = brandConsoleUser($mine, ['platform.access-admin', 'commerce.manage-products', 'commerce.manage-waiting-room']);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($mine->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($user->fresh());
    app(ConsoleScope::class)->resolve($operator, $user);
    app(ConsoleScope::class)->activate((string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $mine, new WaitingRoomSettingsData(admitPerInterval: 10, admissionTtlMinutes: 15));

    expect(WaitingRoomSettings::forBrand($mine->getKey())->admit_per_interval)->toBe(10)
        ->and(fn () => $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $sibling, new WaitingRoomSettingsData(10, 15)))->toThrow(ModelNotFoundException::class);
});

it('lets a system actor through the row rule', function (): void {
    $brand = Brand::factory()->create();
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    $system->dispatch(UpdateWaitingRoomSettings::class, $brand, new WaitingRoomSettingsData(admitPerInterval: 25, admissionTtlMinutes: 20));
    $created = $system->dispatch(SaveProduct::class, $brand, null, productConsoleData());

    expect(WaitingRoomSettings::forBrand($brand->getKey())->admit_per_interval)->toBe(25)
        ->and($created->brand_id)->toBe($brand->getKey());
});

it('asks every product and settings Query for its own capability', function (): void {
    $brand = Brand::factory()->create();
    $product = productOf($brand);
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([
        [ProductsQuery::class, [$brand->getKey()]],
        [ManagedProductsQuery::class, [$brand->getKey()]],
        [ProductVariantsQuery::class, $product],
        [CommerceBrandSettingsQuery::class, [$brand->getKey()]],
        [WaitingRoomSettingsQuery::class, [$brand->getKey()]],
    ] as [$query, $argument]) {
        expect(fn () => $dispatcher->query($query, $argument))->toThrow(AuthorizationDenied::class);
    }
});

it('keeps a foreign brand\'s products out of the product Queries', function (): void {
    $mine = Brand::factory()->create();
    $foreign = productConsoleForeignBrand();
    productOf($mine, ['name' => 'Mine', 'slug' => 'mine']);
    productOf($foreign, ['name' => 'Theirs', 'slug' => 'theirs']);
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(ProductsQuery::class, [$mine->getKey()])->pluck('name')->all())->toBe(['Mine'])
        ->and($system->query(ManagedProductsQuery::class, [$mine->getKey()])->pluck('name')->all())->toBe(['Mine'])
        ->and($system->query(ProductsQuery::class, [])->count())->toBe(0);
});

it('reads a product\'s variants in order and no other product\'s', function (): void {
    $brand = Brand::factory()->create();
    $product = productOf($brand, ['slug' => 'with-variants']);
    $other = productOf($brand, ['slug' => 'other']);

    foreach ([[$product, 'Large', 1], [$product, 'Small', 0], [$other, 'Elsewhere', 0]] as [$owner, $label, $position]) {
        $variant = ProductVariant::factory()->make(['label' => $label, 'position' => $position, 'product_id' => $owner->getKey()]);
        $variant->brand_id = $brand->getKey();
        $variant->save();
    }

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(ProductVariantsQuery::class, $product)->pluck('label')->all())->toBe(['Small', 'Large']);
});

it('keeps a foreign brand\'s settings out of the settings Queries', function (): void {
    $mine = Brand::factory()->create();
    $foreign = productConsoleForeignBrand();

    foreach ([$mine, $foreign] as $brand) {
        CommerceBrandSettings::factory()->create(['brand_id' => $brand->getKey()]);
        WaitingRoomSettings::factory()->create(['brand_id' => $brand->getKey()]);
    }

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(CommerceBrandSettingsQuery::class, [$mine->getKey()])->pluck('brand_id')->all())->toBe([$mine->getKey()])
        ->and($system->query(WaitingRoomSettingsQuery::class, [$mine->getKey()])->pluck('brand_id')->all())->toBe([$mine->getKey()])
        ->and($system->query(WaitingRoomSettingsQuery::class, [])->count())->toBe(0);
});
