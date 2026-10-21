<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * One seed shared by every test of a file (#585).
 *
 * The demo-seed files ran the whole `konventix:seed` once per test — DryRunTest
 * three times with the same answers, SeedDemoDataSlicesTest seven times — and
 * each run costs 5-15 s locally, 30-70 s on a busy runner. Under RefreshDatabase
 * every test still gets its own transaction; this only changes what that
 * transaction starts from:
 *
 * - the first test of the file seeds inside RefreshDatabase's wrapping
 *   transaction, exactly as a per-test seed did, then commits it and opens a
 *   new wrapping transaction for the rest of its own body;
 * - every later test of the same file starts on top of that committed seed
 *   and rolls its own writes back as usual. `TestCase::setUp()` creates no
 *   localhost brand for it — the committed seed already holds the first
 *   test's one, released from localhost the way the seed requires — and the
 *   faked disks the seed wrote to are restored after their per-test fake
 *   emptied them;
 * - the first test of any *other* file finds the seed held by somebody else
 *   and resets `RefreshDatabaseState::$migrated`, so it migrates fresh before
 *   it begins — no committed row ever reaches a file that did not ask for it.
 *
 * A file opts in from its `beforeEach()`, so every test in it shares the seed:
 * a test that needs a database without it, or that must watch the seed run,
 * belongs in another file (`.ai/rules/tests.md`).
 */
final class SharedSeed
{
    /** The test class (one per Pest file) whose seed is committed, if any. */
    private static ?string $heldBy = null;

    /** What was seeded, so a second, different seed in the same file fails loudly. */
    private static ?string $key = null;

    /** @var array<string, string> disk name => snapshot directory */
    private static array $diskSnapshots = [];

    /**
     * Seed once for the file `$test` belongs to, or reuse the seed its first
     * test committed.
     *
     * @param  string  $key  what `$seed` produces (its parameters), compared on reuse
     * @param  list<string>  $disks  faked disks the seed writes files to, restored for every later test
     */
    public static function once(TestCase $test, string $key, array $disks, Closure $seed): void
    {
        if (self::isHeldBy($test::class)) {
            if (self::$key !== $key) {
                throw new LogicException(sprintf('%s already shares the seed [%s]; a file shares one seed, not [%s].', $test::class, self::$key, $key));
            }

            self::restoreDisks();

            return;
        }

        $seed();

        DB::commit();
        DB::beginTransaction();

        self::snapshotDisks($disks);
        self::$heldBy = $test::class;
        self::$key = $key;
    }

    public static function isHeldBy(string $testClass): bool
    {
        return self::$heldBy === $testClass;
    }

    /**
     * Called before every test's RefreshDatabase: a seed another file
     * committed is migrated away before this test begins.
     */
    public static function releaseUnlessHeldBy(string $testClass): void
    {
        if (self::$heldBy === null || self::$heldBy === $testClass) {
            return;
        }

        self::$heldBy = null;
        self::$key = null;
        self::$diskSnapshots = [];

        RefreshDatabaseState::$migrated = false;
    }

    /**
     * @param  list<string>  $disks
     */
    private static function snapshotDisks(array $disks): void
    {
        $files = new Filesystem;
        $token = ParallelTesting::token();
        self::$diskSnapshots = [];

        foreach ($disks as $disk) {
            $snapshot = storage_path('framework/testing/shared-seed'.($token ? "_test_{$token}" : '').'/'.$disk);

            $files->deleteDirectory($snapshot);
            $files->ensureDirectoryExists($snapshot);
            $files->copyDirectory(Storage::disk($disk)->path(''), $snapshot);

            self::$diskSnapshots[$disk] = $snapshot;
        }
    }

    private static function restoreDisks(): void
    {
        $files = new Filesystem;

        foreach (self::$diskSnapshots as $disk => $snapshot) {
            $files->copyDirectory($snapshot, Storage::disk($disk)->path(''));
        }
    }
}
