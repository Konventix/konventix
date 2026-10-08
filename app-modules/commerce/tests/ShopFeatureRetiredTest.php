<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Features\BrandFeatureRegistry;

/**
 * ADR-0080 point 1: `commerce:shop` is gone — not in the brand page's
 * Features card, and not in Pennant's store, where a brand that once
 * switched it on left a row. The waiting room's rows stay.
 */
it('no longer lists the shop among the brand features, and keeps the waiting room', function (): void {
    $names = array_map(
        fn ($feature): string => $feature->name,
        app(BrandFeatureRegistry::class)->all(),
    );

    expect($names)->not->toContain('commerce:shop')
        ->and($names)->toContain('commerce:waiting-room');
});

it('forgets every stored commerce:shop value and keeps the waiting room\'s', function (): void {
    DB::table('features')->insert([
        ['name' => 'commerce:shop', 'scope' => 'brand-a', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'commerce:waiting-room', 'scope' => 'brand-a', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_100000_forget_the_commerce_shop_feature.php');
    $migration->up();

    expect(DB::table('features')->where('name', 'commerce:shop')->count())->toBe(0)
        ->and(DB::table('features')->where('name', 'commerce:waiting-room')->count())->toBe(1);
});
