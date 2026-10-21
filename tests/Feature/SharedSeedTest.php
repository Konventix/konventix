<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Tests\SharedSeed;

/*
 * The mechanism behind the one-seed-per-file demo tests (#585), on a seed
 * small enough to count: a file's tests share what its first test seeded,
 * never what a test wrote itself, and the next file starts from a fresh
 * migration. Every assertion here also holds when a filter runs one test
 * alone — that test then is the one that seeds.
 */
beforeEach(function (): void {
    Storage::fake('shared-seed-probe');

    SharedSeed::once($this, 'one probe brand', ['shared-seed-probe'], function (): void {
        Brand::factory()->create(['slug' => 'shared-seed-probe']);
        Storage::disk('shared-seed-probe')->put('seeded.txt', 'from the seed');
    });
});

it('keeps what the seed wrote and rolls back what a test wrote', function () {
    expect(SharedSeed::isHeldBy($this::class))->toBeTrue()
        ->and(Brand::query()->where('slug', 'shared-seed-probe')->count())->toBe(1)
        ->and(Storage::disk('shared-seed-probe')->get('seeded.txt'))->toBe('from the seed');

    Brand::factory()->create(['slug' => 'shared-seed-probe-own-write']);
    Storage::disk('shared-seed-probe')->put('own.txt', 'from the test');
});

it('starts the next test of the file from the seed alone', function () {
    expect(Brand::query()->where('slug', 'shared-seed-probe')->count())->toBe(1)
        ->and(Brand::query()->where('slug', 'shared-seed-probe-own-write')->exists())->toBeFalse()
        ->and(Storage::disk('shared-seed-probe')->get('seeded.txt'))->toBe('from the seed')
        ->and(Storage::disk('shared-seed-probe')->exists('own.txt'))->toBeFalse()
        // TestCase made no second localhost brand on top of the seed: the
        // committed one is the first test's, and host is unique.
        ->and(BrandDomain::query()->where('host', 'localhost')->count())->toBe(1);
});

it('refuses a second, different seed in the same file', function () {
    SharedSeed::once($this, 'another seed', [], fn () => null);
})->throws(LogicException::class, 'a file shares one seed');

it('migrates the seed away before the first test of another file', function () {
    SharedSeed::releaseUnlessHeldBy('P\Tests\Feature\AnotherFileTest');

    expect(SharedSeed::isHeldBy($this::class))->toBeFalse()
        ->and(RefreshDatabaseState::$migrated)->toBeFalse();
});
