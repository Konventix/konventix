<?php

declare(strict_types=1);

use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\User;

/**
 * A6 (spec 0.24.2): `CartPricing::price` takes the lines and variants the
 * controller already loaded. Helpers prefixed `pricingReuse*`.
 */
function pricingReuseCount(array $queries, string $table): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"'.$table.'"')));
}

/** @return array{0: User, 1: Cart} */
function pricingReuseCart(object $brand, int $lines): array
{
    $user = shopBudgetCart($brand, $lines);

    return [$user, Cart::query()->where('payer_user_id', $user->getKey())->firstOrFail()];
}

it('prices the same with supplied lines and variants and without', function (): void {
    $brand = $this->withBrand();
    [, $cart] = pricingReuseCart($brand, 3);
    $lines = $cart->lines()->get();
    $variants = ProductVariant::query()->whereIn('id', $lines->pluck('ref_id'))->with('product')->get()->keyBy('id');

    $plain = app(CartPricing::class)->price($cart);
    $reused = app(CartPricing::class)->price($cart, liveLines: $lines, variants: $variants);

    expect($reused->calculation->totalGross)->toBe($plain->calculation->totalGross)
        ->and($reused->listLineGross)->toBe($plain->listLineGross)
        ->and($reused->subtotalGross)->toBe($plain->subtotalGross)
        ->and($reused->lines)->toEqual($plain->lines);
});

it('does not reload lines, variants or products when they are supplied', function (): void {
    $brand = $this->withBrand();
    [, $cart] = pricingReuseCart($brand, 3);
    $lines = $cart->lines()->get();
    $variants = ProductVariant::query()->whereIn('id', $lines->pluck('ref_id'))->with('product')->get()->keyBy('id');

    $queries = queryBudgetQueries(fn () => app(CartPricing::class)->price($cart, liveLines: $lines, variants: $variants));

    expect(pricingReuseCount($queries, 'cart_lines'))->toBe(0)
        ->and(pricingReuseCount($queries, 'product_variants'))->toBe(0)
        ->and(pricingReuseCount($queries, 'products'))->toBe(0);
});

it('falls back to its own queries when the variants come without their products', function (): void {
    $brand = $this->withBrand();
    [, $cart] = pricingReuseCart($brand, 2);
    $lines = $cart->lines()->get();
    $bare = ProductVariant::query()->whereIn('id', $lines->pluck('ref_id'))->get()->keyBy('id');

    $queries = queryBudgetQueries(fn () => app(CartPricing::class)->price($cart, liveLines: $lines, variants: $bare));

    expect(pricingReuseCount($queries, 'products'))->toBe(1);
});

it('reads the variants and products once on the cart page', function (): void {
    $brand = $this->withBrand();
    [$user] = pricingReuseCart($brand, 3);
    $this->actingAs($user)->get('/cart')->assertOk();

    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/cart')->assertOk());

    // cart_lines: the live lines, the removed-lines read for the undo window and the cart badge.
    expect(pricingReuseCount($queries, 'cart_lines'))->toBe(3, implode("\n", $queries))
        ->and(pricingReuseCount($queries, 'product_variants'))->toBe(1)
        ->and(pricingReuseCount($queries, 'products'))->toBeLessThanOrEqual(1);
});

it('prices once on the confirm page', function (): void {
    $brand = $this->withBrand();
    SettlementAccount::factory()->bankTransfer()->offered()->create();
    [$user] = pricingReuseCart($brand, 2);
    $account = SettlementAccount::query()->firstOrFail();

    $this->actingAs($user)->post('/cart/choose', ['account' => $account->id])->assertRedirect();

    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/cart/confirm')->assertOk());

    expect(pricingReuseCount($queries, 'cart_lines'))->toBe(2, implode("\n", $queries));
});
