<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0081 point 3: no payer-facing manual option. A brand without any
 * payer-selectable account cannot check out paid items; its cart says so,
 * its organizers are warned, and a rollout command lists such brands.
 *
 * Helper names prefixed `noPayment*` — Pest helpers are process-global.
 */
function noPaymentCart(string $payerUserId): Cart
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::query()->first() ?? Operator::factory()->create())->save();

    $cart = app(OpenCart::class)->handle($brand->getKey(), $payerUserId);
    CartLine::factory()->forCart($cart)->registration()->create([
        'ref_id' => (string) Str::ulid(),
        'label' => 'Season Pass',
        'unit_amount_net' => '20.00',
        'quantity' => 1,
        'position' => 1,
    ]);

    return $cart->fresh();
}

it('refuses checkout at a brand without any payment option', function (): void {
    $user = User::factory()->create();
    noPaymentCart($user->getKey());

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('cart/Show')->where('cart.accounts', []));

    $this->actingAs($user)
        ->post('/cart/choose', ['account' => 'manual'])
        ->assertSessionHasErrors('account');

    $this->actingAs($user)
        ->post('/cart/checkout', ['account' => (string) Str::ulid()])
        ->assertSessionHasErrors('account');

    expect(Order::query()->count())->toBe(0);
});

it('warns the console that a brand without any payment option cannot check out', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.manage-settlement-account']);
    $brand = test()->withBrand();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/settlement-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands.0.id', (string) $brand->getKey())
            ->where('brands.0.takesNoPayment', true));

    // The console request left no ambient brand (tests.md); set it again.
    $this->withBrand($brand);
    cartCheckoutAccount();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/settlement-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('brands.0.takesNoPayment', false));
});

it('lists brands without any payment option for the rollout', function (): void {
    $brand = test()->withBrand();

    Artisan::call('commerce:brands-without-payment');

    expect(Artisan::output())->toContain($brand->name);
});
