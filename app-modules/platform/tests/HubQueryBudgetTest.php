<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;

/**
 * The query budget of the live hub for an admitted member (0.24.0 spec §7),
 * against the real registry — every card and link the modules register at
 * boot — from a warm per-brand cache.
 */
it('serves the logged-in hub within its query budget', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    event(hubAdmitted($brand->id, $user->id, (string) Str::ulid()));

    queryBudgetQueries(fn () => $this->actingAs($user)->get('/live')->assertOk());
    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/live')->assertOk());

    // measured 2026-10-12; lower is fine, higher fails (13 before Task 6; 6 with the brand and operator rows from the cache, 0.24.2 B8, 5 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($queries))->toBeLessThanOrEqual(6, implode("\n", $queries));
});
