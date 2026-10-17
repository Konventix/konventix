<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;

/**
 * The order list finds orders by buyer name, billing e-mail, the payer's
 * username and the invoice number (#486). Helpers `commerceOperator()`,
 * and `deferredInvoiceOrder()` come from the module's tests.
 */
function orderSearchIds(object $test, User $admin, string $term): array
{
    return collect($test->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders?search='.urlencode($term))
        ->assertOk()
        ->viewData('page')['props']['orders']['data'])->pluck('id')->sort()->values()->all();
}

it('finds an order by billing name, billing e-mail or the payer\'s username', function (): void {
    [, $admin] = commerceOperator();
    $brand = $this->withBrand();

    $anna = deferredInvoiceOrder(party: BillingPartyData::ofAccount('Anna Beispiel', 'anna@beispiel.example'));
    $other = deferredInvoiceOrder(party: BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'));

    $kid = User::factory()->create(['name' => 'Kasse Kind', 'username' => 'kassenkind']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $kid->getKey()]);
    $kids = deferredInvoiceOrder(payer: $kid, party: BillingPartyData::ofAccount('Someone Else', 'else@example.test'));

    expect(orderSearchIds($this, $admin, 'Anna Bei'))->toBe([$anna->id])
        ->and(orderSearchIds($this, $admin, 'anna@beispiel'))->toBe([$anna->id])
        ->and(orderSearchIds($this, $admin, 'kassenkind'))->toBe([$kids->id])
        ->and(orderSearchIds($this, $admin, 'Kasse Kind'))->toBe([$kids->id])
        ->and(orderSearchIds($this, $admin, 'nobody-by-that-name'))->toBe([])
        ->and($other->id)->toBeString();
});

it('does not resolve a payer outside a brand user\'s brands', function (): void {
    commerceOperator();
    $brand = $this->withBrand();

    // A member of another brand only: a brand-limited viewer must not find
    // the payer by username, an operator-wide viewer does.
    $stranger = User::factory()->create(['name' => 'Stranger Danger', 'username' => 'strangerdanger']);
    BrandMembership::factory()->create(['brand_id' => Brand::factory()->create()->getKey(), 'user_id' => $stranger->getKey()]);
    $order = deferredInvoiceOrder(payer: $stranger);

    $viewer = User::factory()->create();
    foreach (['platform.access-admin', 'commerce.view-orders'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $role = Role::query()->create(['name' => 'Brand orders', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'commerce.view-orders']);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $viewer->getMorphClass(),
        'model_id' => $viewer->id,
        'brand_id' => $brand->getKey(),
    ]);

    expect(orderSearchIds($this, $viewer, 'strangerdanger'))->toBe([])
        ->and(orderSearchIds($this, $viewer, ''))->toBe([$order->id]);
});
