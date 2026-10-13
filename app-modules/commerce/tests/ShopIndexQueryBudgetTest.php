<?php

declare(strict_types=1);

use Konventix\Commerce\Models\Product;
use Konventix\Commerce\WaitingRoom\AdmitFromWaitingRoom;
use Konventix\Commerce\WaitingRoom\TicketCookie;
use Konventix\Platform\Models\Brand;

/**
 * Query budgets for Commerce's hot public paths (0.24.0 spec §4d, §7): the
 * shop index, the cart and the waiting room's pass-through. Each budget is
 * the count measured on 2026-10-12 after the per-brand cache and the batch
 * image read; lower is fine, higher fails.
 *
 * Helper names prefixed `shopBudget*` — Pest helpers are process-global.
 */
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

it('serves the cart within its query budget, whatever the number of lines', function (): void {
    $brand = $this->withBrand();
    $one = shopBudgetCart($brand, 1);
    $five = shopBudgetCart($brand, 5);

    queryBudgetQueries(fn () => $this->actingAs($one)->get('/cart')->assertOk());
    queryBudgetQueries(fn () => $this->actingAs($five)->get('/cart')->assertOk());
    $oneLine = queryBudgetQueries(fn () => $this->actingAs($one)->get('/cart')->assertOk());
    $fiveLines = queryBudgetQueries(fn () => $this->actingAs($five)->get('/cart')->assertOk());

    // measured 2026-10-12; lower is fine, higher fails (30 before Task 6; 22 once the brand and operator rows came from the cache, 0.24.2 B8, 21 measured; 18 once the cart badge, avatar URL and theme choice were counted or cached once per request, 0.24.2 B10-B12, 17 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($fiveLines))->toBeLessThanOrEqual(18, implode("\n", $fiveLines))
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
