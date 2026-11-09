<?php

declare(strict_types=1);

/*
 * What a failed `test:php` shard left in its worker databases (#752).
 *
 * `statement_timeout` ended a `FittingSeatRows` count after 180 s three
 * times in 8 pipelines, in a database the seed made with 112 seat rows,
 * where the count takes a millisecond. Without statistics that query is
 * quadratic in the table, so something makes the tables far bigger than the
 * seed. This lists, for every `testing_test_*` worker database, the 15
 * tables with the most live rows and their dead rows, so the next failure
 * shows whether data piles up across the files of a shard and where.
 *
 * Diagnostics only: it never fails the job (`after_script`, `|| true`).
 */
try {
    $admin = new PDO('pgsql:host=postgres;dbname=testing', 'konventix', 'password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $databases = $admin->query("select datname from pg_database where datname like 'testing\\_test\\_%' order by 1")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($databases as $database) {
        $pdo = new PDO("pgsql:host=postgres;dbname={$database}", 'konventix', 'password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $rows = $pdo->query('select relname, n_live_tup, n_dead_tup from pg_stat_user_tables order by n_live_tup desc limit 15')->fetchAll(PDO::FETCH_ASSOC);

        echo "--- {$database}: ".implode(', ', array_map(fn (array $row): string => "{$row['relname']} {$row['n_live_tup']}/{$row['n_dead_tup']}", $rows)).PHP_EOL;
    }
} catch (Throwable $e) {
    echo 'ci-db-growth: '.$e->getMessage().PHP_EOL;
}
