<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Pdo\Pgsql;

/**
 * Behind a transaction-mode PgBouncer a named prepare is a liability: below
 * libpq 17 PDO destroys it with a plain SQL `DEALLOCATE pdo_stmt_…` the pooler
 * does not track (SQLSTATE 26000, then 25P02 inside a transaction). The pgsql
 * connection therefore disables named prepares (0.24.0).
 */
it('disables named server-side prepares on the live pgsql connection', function (): void {
    $pdo = DB::connection('pgsql')->getPdo();

    expect($pdo->getAttribute(Pgsql::ATTR_DISABLE_PREPARES))->toBeTrue()
        // Laravel merges the option with its defaults rather than replacing them.
        ->and($pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_EXCEPTION);
});

it('leaves no named statement on the server across a multi-statement transaction', function (): void {
    $result = DB::transaction(function (): int {
        DB::select('select ?::int as value', [1]);
        DB::insert('insert into cache (key, value, expiration) values (?, ?, ?)', ['pdo-prepares-probe', 'x', time() + 60]);
        DB::update('update cache set value = ? where key = ?', ['y', 'pdo-prepares-probe']);

        return (int) DB::scalar('select count(*) from pg_prepared_statements');
    });

    expect($result)->toBe(0)
        ->and(DB::table('cache')->where('key', 'pdo-prepares-probe')->value('value'))->toBe('y');
});

it('can be switched back to named prepares through the environment', function (): void {
    putenv('DB_PGSQL_DISABLE_PREPARES=false');
    $_ENV['DB_PGSQL_DISABLE_PREPARES'] = 'false';
    $_SERVER['DB_PGSQL_DISABLE_PREPARES'] = 'false';

    try {
        $config = require base_path('config/database.php');

        expect($config['connections']['pgsql']['options'][Pgsql::ATTR_DISABLE_PREPARES])->toBeFalse();
    } finally {
        putenv('DB_PGSQL_DISABLE_PREPARES');
        unset($_ENV['DB_PGSQL_DISABLE_PREPARES'], $_SERVER['DB_PGSQL_DISABLE_PREPARES']);
    }
});
