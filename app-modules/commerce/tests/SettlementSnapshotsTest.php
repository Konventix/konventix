<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MissingAttributeException;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Identity\Models\User;

/**
 * A5 (spec 0.24.2): offerable accounts per brand in scope `settlement`;
 * never credentials; `isOffered()` evaluated at call time; products-only
 * derived from the loaded lines. Helpers prefixed `settlementSnap*`.
 */
beforeEach(function (): void {
    config([
        'cache.stores.settlement-snap-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'settlement-snap-test',
    ]);
    app()->forgetScopedInstances();
});

function settlementSnapCount(array $queries): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"settlement_accounts"')));
}

/** A member with one product line in an open cart. */
function settlementSnapCartOwner(object $brand): User
{
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $product = Product::factory()->published()->create();
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();
    app(AddProductToCart::class)->handle($cart, $variant, 1);

    return $user;
}

it('reads the live accounts once and then from the cache', function (): void {
    $brand = $this->withBrand();
    SettlementAccount::factory()->bankTransfer()->offered()->create();

    expect(app(OfferedSettlementAccounts::class)->displayForBrand($brand->id))->toHaveCount(1);

    app()->forgetScopedInstances();
    $queries = queryBudgetQueries(fn () => expect(app(OfferedSettlementAccounts::class)->displayForBrand($brand->id))->toHaveCount(1));

    expect(settlementSnapCount($queries))->toBe(0);
});

it('asks the cache once per request however often the cart page asks', function (): void {
    $brand = $this->withBrand();
    SettlementAccount::factory()->bankTransfer()->offered()->create();
    $owner = settlementSnapCartOwner($brand);
    $this->actingAs($owner)->get('/cart')->assertOk();

    $queries = queryBudgetQueries(fn () => $this->actingAs($owner)->get('/cart')->assertOk());

    expect(settlementSnapCount($queries))->toBe(0);
});

it('shows a newly connected account and drops a disconnected one on the next request', function (): void {
    $brand = $this->withBrand();
    $first = SettlementAccount::factory()->bankTransfer()->offered()->create();
    $offered = fn () => app(OfferedSettlementAccounts::class)->displayForBrand($brand->id)->pluck('id')->all();

    expect($offered())->toBe([$first->id]);

    $second = SettlementAccount::factory()->onSite()->offered()->create();
    app()->forgetScopedInstances();
    expect($offered())->toBe([$first->id, $second->id]);

    $first->update(['disconnected_at' => now()]);
    app()->forgetScopedInstances();
    expect($offered())->toBe([$second->id]);
});

it('does not move the cache on a capabilities-only write', function (): void {
    $brand = $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->offered()->create();
    app(OfferedSettlementAccounts::class)->displayForBrand($brand->id);

    $account->update(['capabilities_checked_at' => now()]);
    app()->forgetScopedInstances();
    $queries = queryBudgetQueries(fn () => app(OfferedSettlementAccounts::class)->displayForBrand($brand->id));

    expect(settlementSnapCount($queries))->toBe(0);
});

it('never holds credentials', function (): void {
    $brand = $this->withBrand();
    SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_MOLLIE, 'connected_at' => now(), 'credentials' => ['api_key' => 'live_secret_key']]);

    expect(SettlementAccount::DISPLAY_COLUMNS)->not->toContain('credentials', 'provider_account_id', 'capabilities')
        ->and(json_encode(SettlementAccount::displayRowsFor($brand->id)))->not->toContain('live_secret_key');

    $account = app(OfferedSettlementAccounts::class)->displayForBrand($brand->id)->first();
    expect(fn () => $account->credentials)->toThrow(MissingAttributeException::class);
});

it('judges isOffered at call time, not at cache time', function (): void {
    $brand = $this->withBrand();
    config(['services.stripe.secret' => 'sk_test_a', 'services.stripe.webhook_secret' => 'whsec_a']);
    SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_STRIPE, 'connected_at' => now()]);

    expect(app(OfferedSettlementAccounts::class)->displayForBrand($brand->id))->toHaveCount(1);

    // No database write: the instance just lost its Stripe key.
    config(['services.stripe.secret' => null]);
    app()->forgetScopedInstances();

    expect(app(OfferedSettlementAccounts::class)->displayForBrand($brand->id))->toHaveCount(0);
});

it('derives products-only from the loaded lines without asking the database', function (): void {
    $brand = $this->withBrand();
    SettlementAccount::factory()->onSite()->offered()->create();
    SettlementAccount::factory()->bankTransfer()->offered()->create();
    $owner = settlementSnapCartOwner($brand);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $owner->getKey());
    $lines = $cart->lines()->get();

    $queries = queryBudgetQueries(function () use ($cart, $lines): void {
        $providers = app(OfferedSettlementAccounts::class)->displayForCart($cart, $lines)->pluck('provider')->all();
        expect($providers)->toBe([SettlementAccount::PROVIDER_BANK_TRANSFER]);
    });

    expect(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"cart_lines"'))))->toBe(0);
});

it('checks the arbiter row fresh when the order is placed', function (): void {
    $brand = $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->offered()->create();
    app(OfferedSettlementAccounts::class)->displayForBrand($brand->id);

    $account->update(['disconnected_at' => now()]);

    expect(SettlementAccount::liveAccountFor($brand->id, $account->id))->toBeNull();
});

it('bumps on create and on delete, and the cached rows hold no secret column', function (): void {
    $brand = $this->withBrand();
    $offered = fn () => app(OfferedSettlementAccounts::class)->displayForBrand($brand->id)->pluck('id')->all();

    expect($offered())->toBe([]);

    $account = SettlementAccount::factory()->create([
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'connected_at' => now(),
        'credentials' => ['api_key' => 'live_secret_key'],
        'provider_account_id' => 'org_secret_id',
        'capabilities' => ['secret_cap' => true],
    ]);
    app()->forgetScopedInstances();
    expect($offered())->toBe([$account->id]);

    $rows = json_encode(SettlementAccount::displayRowsFor($brand->id));
    expect($rows)->not->toContain('live_secret_key')->not->toContain('org_secret_id')->not->toContain('secret_cap');

    $account->delete();
    app()->forgetScopedInstances();
    expect($offered())->toBe([]);
});
