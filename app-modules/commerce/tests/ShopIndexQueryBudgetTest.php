<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\WaitingRoom\AdmitFromWaitingRoom;
use Konventix\Commerce\WaitingRoom\TicketCookie;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

/**
 * Query budgets for Commerce's hot public paths (0.24.0 spec §4d, §7): the
 * shop index, the cart and the waiting room's pass-through. Each budget is
 * the count measured on 2026-10-12 after the per-brand cache and the batch
 * image read; lower is fine, higher fails.
 *
 * Helper names prefixed `shopBudget*` — Pest helpers are process-global.
 */
function shopBudgetProducts(Brand $brand, int $count): void
{
    Storage::fake('media');

    for ($i = 0; $i < $count; $i++) {
        $image = MediaItem::factory()->make();
        $image->brand_id = $brand->getKey();
        $image->save();

        $product = Product::factory()->published()->create(['image_media_id' => $image->getKey()]);
        ProductVariant::factory()->for($product, 'product')->withCapacity(10)->create();
    }
}

/**
 * @param  list<string>  $queries
 */
function shopBudgetMediaQueries(array $queries): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"media_items"')));
}

it('reads every product picture on the shop index in one query', function (): void {
    $brand = $this->withBrand();
    shopBudgetProducts($brand, 10);

    queryBudgetQueries(fn () => $this->get('/shop')->assertOk());
    $queries = queryBudgetQueries(fn () => $this->get('/shop')->assertOk());

    // Measured 2026-10-12: 10 image lookups before the batch read (one per
    // product), 1 after.
    expect(shopBudgetMediaQueries($queries))->toBe(1);
});

it('serves the shop index within its query budget', function (): void {
    $brand = $this->withBrand();
    shopBudgetProducts($brand, 10);

    queryBudgetQueries(fn () => $this->get('/shop')->assertOk());
    $queries = queryBudgetQueries(fn () => $this->get('/shop')->assertOk());

    // measured 2026-10-12; lower is fine, higher fails. 21 before Task 6:
    // ten image lookups, the brand read three times, the operator twice and
    // the nav's product check. 6 once the brand and operator rows came from
    // the cache (0.24.2 B8; 5 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($queries))->toBeLessThanOrEqual(6, implode("\n", $queries))
        ->and(implode("\n", $queries))->not->toContain('"features"');
});

/**
 * A cart of `$lines` product lines, each a product of its own with a
 * picture, for a fresh member.
 */
function shopBudgetCart(Brand $brand, int $lines): User
{
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $before = ProductVariant::query()->pluck('id')->all();
    shopBudgetProducts($brand, $lines);

    foreach (ProductVariant::query()->whereKeyNot($before)->get() as $variant) {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
    }

    return $user;
}

it('serves the cart within its query budget, whatever the number of lines', function (): void {
    $brand = $this->withBrand();
    $one = shopBudgetCart($brand, 1);
    $five = shopBudgetCart($brand, 5);

    queryBudgetQueries(fn () => $this->actingAs($one)->get('/cart')->assertOk());
    queryBudgetQueries(fn () => $this->actingAs($five)->get('/cart')->assertOk());
    $oneLine = queryBudgetQueries(fn () => $this->actingAs($one)->get('/cart')->assertOk());
    $fiveLines = queryBudgetQueries(fn () => $this->actingAs($five)->get('/cart')->assertOk());

    // measured 2026-10-12; lower is fine, higher fails (30 before Task 6; 22 once the brand and operator rows came from the cache, 0.24.2 B8, 21 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($fiveLines))->toBeLessThanOrEqual(22, implode("\n", $fiveLines))
        ->and(count($fiveLines))->toBe(count($oneLine));
});

it('lets an admitted ticket through the waiting room within its query budget', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    shopBudgetProducts($brand, 10);

    $cookie = $this->get('/shop')->getCookie(TicketCookie::name($brand->getKey()))?->getValue();
    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    $pass = fn () => $this->withCookie(TicketCookie::name($brand->getKey()), (string) $cookie)->get('/shop')->assertOk();
    queryBudgetQueries($pass);
    $queries = queryBudgetQueries($pass);

    // measured 2026-10-12; lower is fine, higher fails (21 before Task 6; 6 once the brand and operator rows came from the cache, 0.24.2 B8, 5 measured).
    // The gate itself reads Redis, not the database: the count is the shop
    // index's.
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($queries))->toBeLessThanOrEqual(6, implode("\n", $queries))
        ->and(implode("\n", $queries))->not->toContain('"features"');
});
