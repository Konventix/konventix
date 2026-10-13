<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ChangeCartLineQuantity;
use Konventix\Commerce\Actions\RemoveCartLine;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Exceptions\StockExhaustedException;
use Konventix\Commerce\Gdpr\CommerceGdprHandler;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;

/**
 * #454 / 0.24.2 S1: stock is consumed last by one conditional UPDATE, so the
 * hot variant row is locked from that UPDATE to the commit only. Helper names
 * prefixed `stockLast*` (Pest helpers are process-global, .ai/rules/tests.md).
 */
function stockLastVariant(int $capacity = 10): ProductVariant
{
    return ProductVariant::factory()->for(Product::factory()->create(), 'product')->withCapacity($capacity)->create();
}

/**
 * @return list<string>
 */
function stockLastLog(Closure $work): array
{
    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    $work();

    return $statements;
}

/**
 * @param  list<string>  $statements
 */
function stockLastFirst(array $statements, Closure $match): ?int
{
    foreach ($statements as $index => $sql) {
        if ($match($sql)) {
            return $index;
        }
    }

    return null;
}

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function stockLastWrites(array $statements): array
{
    return array_values(array_filter(
        $statements,
        static fn (string $sql): bool => str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete'),
    ));
}

it('consumes the stock last: after the cart lock and the line write, and never locks the variant row', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(10);
    $cart = Cart::factory()->create();

    $statements = stockLastLog(fn () => app(AddProductToCart::class)->handle($cart, $variant, 2));

    $cartLock = stockLastFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "carts"') && str_contains($sql, 'for update'));
    $lineWrite = stockLastFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "cart_lines"'));
    $stockUpdate = stockLastFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'update "product_variants"'));
    $writes = stockLastWrites($statements);

    expect($cartLock)->not->toBeNull()
        ->and($lineWrite)->toBeGreaterThan($cartLock)
        ->and($stockUpdate)->toBeGreaterThan($lineWrite)
        ->and(end($writes))->toStartWith('update "product_variants"')
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"product_variants"') && str_contains($sql, 'for update')))->toBeEmpty()
        ->and($variant->refresh()->stock_consumed)->toBe(2);
});

it('refuses a sold-out add before any lock or write and throws StockExhaustedException', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(3);
    $variant->forceFill(['stock_consumed' => 3])->save();
    $cart = Cart::factory()->create();

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))->toThrow(StockExhaustedException::class);

    expect(stockLastWrites($statements))->toBeEmpty()
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'for update')))->toBeEmpty()
        ->and(CartLine::query()->count())->toBe(0)
        ->and($variant->refresh()->stock_consumed)->toBe(3);

    Event::assertNotDispatched(StockExhausted::class);
});

it('rolls the line back when the last unit goes between the pre-check and the UPDATE', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(3);
    $cart = Cart::factory()->create();
    $rivalWon = false;

    // A concurrent buyer takes the stock right after our line was written.
    DB::listen(function (QueryExecuted $query) use (&$rivalWon, $variant): void {
        if (! $rivalWon && str_starts_with(strtolower($query->sql), 'insert into "cart_lines"')) {
            $rivalWon = true;
            DB::table('product_variants')->where('id', $variant->getKey())->update(['stock_consumed' => 3]);
        }
    });

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 2))->toThrow(StockExhaustedException::class);

    // The rival's bump lived in the rolled-back transaction too (same connection under RefreshDatabase).
    expect(CartLine::query()->count())->toBe(0)
        ->and($variant->refresh()->stock_consumed)->toBe(0);

    Event::assertNotDispatched(StockExhausted::class);
});

it('emits StockExhausted when the UPDATE takes the last unit', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(2);
    $cart = Cart::factory()->create();

    app(AddProductToCart::class)->handle($cart, $variant, 2);

    Event::assertDispatchedTimes(StockExhausted::class, 1);
});

it('changes a quantity with the stock UPDATE as the last write and refuses an increase beyond stock', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(5);
    $cart = Cart::factory()->create();
    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);

    $statements = stockLastLog(fn () => app(ChangeCartLineQuantity::class)->handle($line, 4));
    $writes = stockLastWrites($statements);

    expect(end($writes))->toStartWith('update "product_variants"')
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"product_variants"') && str_contains($sql, 'for update')))->toBeEmpty()
        ->and($variant->refresh()->stock_consumed)->toBe(4);

    expect(fn () => app(ChangeCartLineQuantity::class)->handle($line->refresh(), 9))->toThrow(StockExhaustedException::class);
    expect($variant->refresh()->stock_consumed)->toBe(4)
        ->and($line->refresh()->quantity)->toBe(4);
});

it('releases on removal as the last write and never below zero', function (): void {
    Event::fake([CartLineRemoved::class, StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(5);
    $cart = Cart::factory()->create();
    $line = app(AddProductToCart::class)->handle($cart, $variant, 3);
    // An operator corrected the counter downwards meanwhile.
    $variant->forceFill(['stock_consumed' => 1])->save();

    $statements = stockLastLog(fn () => app(RemoveCartLine::class)->handle($line));
    $writes = stockLastWrites($statements);

    expect(end($writes))->toStartWith('update "product_variants"')
        ->and($variant->refresh()->stock_consumed)->toBe(0);
});

it('locks the cart before it touches a variant when a cart is erased (GDPR)', function (): void {
    Event::fake([CartLineRemoved::class, StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(5);
    $cart = Cart::factory()->create();
    app(AddProductToCart::class)->handle($cart, $variant, 2);

    $statements = stockLastLog(fn () => (new CommerceGdprHandler)->delete(SubjectRef::forUser((string) $cart->payer_user_id), DeletionMode::Erase));

    $cartLock = stockLastFirst($statements, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "carts"') && str_contains($sql, 'for update'));
    $variantTouch = stockLastFirst($statements, fn (string $sql): bool => str_contains($sql, '"product_variants"') && (str_starts_with($sql, 'update') || str_contains($sql, 'for update')));

    expect($cartLock)->not->toBeNull()
        ->and($variantTouch)->toBeGreaterThan($cartLock)
        ->and($variant->refresh()->stock_consumed)->toBe(0);
});

it('releases stock once when the same line is removed twice from a stale model', function (): void {
    Event::fake([CartLineRemoved::class, StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(5);
    $cart = Cart::factory()->create();
    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);
    // Another buyer's units, which a second release must never eat into.
    $variant->forceFill(['stock_consumed' => 5])->save();
    $stale = CartLine::query()->whereKey($line->getKey())->firstOrFail();

    app(RemoveCartLine::class)->handle($line);
    app(RemoveCartLine::class)->handle($stale);

    expect($variant->refresh()->stock_consumed)->toBe(3);
});

it('releases on a quantity decrease as the last write and never below zero', function (): void {
    Event::fake([StockExhausted::class]);
    $this->withBrand();
    $variant = stockLastVariant(5);
    $cart = Cart::factory()->create();
    $line = app(AddProductToCart::class)->handle($cart, $variant, 4);
    $variant->forceFill(['stock_consumed' => 1])->save();

    $statements = stockLastLog(fn () => app(ChangeCartLineQuantity::class)->handle($line->refresh(), 1));
    $writes = stockLastWrites($statements);

    expect(end($writes))->toStartWith('update "product_variants"')
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"product_variants"') && str_contains($sql, 'for update')))->toBeEmpty()
        ->and($variant->refresh()->stock_consumed)->toBe(0)
        ->and($line->refresh()->quantity)->toBe(1);
});
