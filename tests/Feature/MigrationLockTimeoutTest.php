<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * The 0.24.0 index migrations build plain (non-concurrent) indexes on live
 * tables, and the column additions of the same day take an ACCESS EXCLUSIVE
 * lock on them. Each bounds how long it waits for its lock, inside its own
 * transaction only (final review, 0.24.0).
 */
it('waits at most five seconds for its lock, and only inside its own transaction', function (string $path): void {
    $migration = require base_path($path);
    $before = DB::scalar('show lock_timeout');

    // The migrator's own transaction (a savepoint under RefreshDatabase).
    DB::beginTransaction();

    try {
        // Undo first: the suite's schema already has the index or column.
        $migration->down();
        $migration->up();

        expect(DB::scalar('show lock_timeout'))->toBe('5s');
    } finally {
        DB::rollBack();
    }

    expect(DB::scalar('show lock_timeout'))->toBe($before)->not->toBe('5s');
})->with(array_map(
    fn (string $file): string => substr($file, strlen(dirname(__DIR__, 2)) + 1),
    [
        ...glob(dirname(__DIR__, 2).'/app-modules/*/database/migrations/2026_10_12_*index*.php') ?: [],
        ...glob(dirname(__DIR__, 2).'/app-modules/*/database/migrations/2026_10_12_*_add_*.php') ?: [],
    ],
));
