<?php

declare(strict_types=1);

use Database\Seeders\Demo\DemoRushSeeder;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Laravel\Pennant\Feature;

/*
 * The `--rush` fixture, alone in its file: it seeds members twice, once for
 * the shape and once to prove the seed is idempotent, and at 37s it was more
 * than a third of the 92s file it came from (#262). Since #585 it seeds thirty
 * rather than the k6 rush's 1,200 — the loop proves the same thing at thirty,
 * and creating 1,200 accounts one by one was 40 s locally, two minutes on CI —
 * and pins that the seeder, resolved without a binding, still seeds 1,200.
 */
// The seed writes real files through StoreMediaUpload; without a fake disk
// every run of this suite litters the configured media storage. Faked by the
// deployment's configured name rather than 'media' literally: a checkout that
// points MEDIA_DISK at S3 must still be tested against the disk uploads
// actually land on.
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
});

/**
 * The rush fixture (ADR-0047 point 6, `--rush`): a brand a k6 run can hit
 * with a real HTTP client, a capacity-capped instant-settlement ticket, a
 * limited-stock shop item and 1,200 login-ready members. `--rush` alone
 * skips the interactive archetype prompts entirely — this is a fixture
 * step, not a demo walk — so no `expectsQuestion()` chain is needed here,
 * unlike every other test in this file.
 */
it('seeds the rush brand, its capped ticket and its members, 1,200 by default', function () {
    // `tests/Load/ticket-rush.js` logs in as rush+1 … rush+1200: that is the
    // count the command gets when nothing binds another one.
    expect((fn (): int => $this->memberCount)->call(app(DemoRushSeeder::class)))->toBe(1200)
        ->and(DemoRushSeeder::MEMBER_COUNT)->toBe(1200);

    app()->when(DemoRushSeeder::class)->needs('$memberCount')->give(30);

    releaseLocalhostForTest();

    $this->artisan('konventix:seed', ['--rush' => true])->assertSuccessful();

    $brand = Brand::query()->firstWhere('slug', 'rush');
    expect($brand)->not->toBeNull()
        ->and($brand->domains()->value('host'))->toBe('rush.localhost')
        ->and(Feature::for($brand)->active('commerce:waiting-room'))->toBeTrue();

    $type = RegistrationType::withoutBrandScope()->where('brand_id', $brand->getKey())->firstWhere('name', 'Rush ticket');
    expect($type)->not->toBeNull();

    $quota = Quota::withoutBrandScope()->where('brand_id', $brand->getKey())->firstWhere('name', 'Rush capacity');
    expect($quota)->not->toBeNull()
        ->and($quota->capacity)->toBe(300)
        ->and($type->quotas()->whereKey($quota->getKey())->exists())->toBeTrue();

    $product = Product::withoutBrandScope()->where('brand_id', $brand->getKey())->firstWhere('slug', 'rush-shirt');
    expect($product)->not->toBeNull()
        ->and($product->variants()->sole()->stock_capacity)->toBe(200);

    expect(SettlementAccount::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->where('provider', SettlementAccount::PROVIDER_NULL)
        ->exists())->toBeTrue();

    expect(User::query()->where('email', 'like', 'rush+%@konventix.test')->count())->toBe(30)
        ->and(User::query()->firstWhere('email', 'rush+1@konventix.test')->email_verified_at)->not->toBeNull();

    // Re-running must top up nothing further and duplicate nothing.
    $this->artisan('konventix:seed', ['--rush' => true])->assertSuccessful();

    expect(User::query()->where('email', 'like', 'rush+%@konventix.test')->count())->toBe(30)
        ->and(RegistrationType::withoutBrandScope()->where('brand_id', $brand->getKey())->where('name', 'Rush ticket')->count())->toBe(1)
        ->and(Product::withoutBrandScope()->where('brand_id', $brand->getKey())->where('slug', 'rush-shirt')->count())->toBe(1);

    // A run that stopped short tops up the remainder per email rather than
    // skipping because some rush members exist (`seedMembers()`).
    app()->when(DemoRushSeeder::class)->needs('$memberCount')->give(35);

    $this->artisan('konventix:seed', ['--rush' => true])->assertSuccessful();

    expect(User::query()->where('email', 'like', 'rush+%@konventix.test')->count())->toBe(35)
        ->and(User::query()->where('email', 'rush+35@konventix.test')->exists())->toBeTrue()
        ->and(User::query()->where('email', 'rush+1@konventix.test')->count())->toBe(1);
});
