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

    // measured 2026-10-12; lower is fine, higher fails (13 before Task 6).
    // 11 locally on every run; the parallel CI suite once counted 12 (main
    // pipeline 2684) and the extra query is not pinned yet, so the budget
    // allows it and a failure lists the queries to name it.
    expect(count($queries))->toBeLessThanOrEqual(12, implode("\n", $queries));
});
