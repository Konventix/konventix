<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Pdo\Mysql;
use Pdo\Pgsql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'konventix'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'konventix'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'konventix'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // No 'search_path': the server's default resolves to `public`
            // anyway, and setting it costs a `SET` on every connect, which
            // behind PgBouncer is every transaction (0.24.0, spec §2).
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // Unnamed statements only (0.24.0): below libpq 17 PDO destroys a
            // named prepare with a plain SQL `DEALLOCATE pdo_stmt_…`, which a
            // transaction-mode PgBouncer does not track — SQLSTATE 26000, and
            // inside DB::transaction the transaction is lost (25P02). With
            // prepares disabled PDO sends each query through PQexecParams:
            // parameters stay bound on the server (nothing is emulated or
            // interpolated), there is no statement name to deallocate, so
            // every pool mode works, and it is one round trip fewer, since
            // Laravel prepares every query afresh and never reuses a plan.
            // Laravel merges these with its defaults (Connector::getOptions).
            'options' => extension_loaded('pdo_pgsql') ? [
                Pgsql::ATTR_DISABLE_PREPARES => (bool) env('DB_PGSQL_DISABLE_PREPARES', true),
            ] : [],
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'konventix'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic Migration On Startup
    |--------------------------------------------------------------------------
    |
    | The migrator role (`konventix:migrate`) runs pending migrations before
    | the application roles start. Operators can disable this and take over
    | migrations manually by setting AUTO_MIGRATE=false.
    |
    */

    'auto_migrate' => env('AUTO_MIGRATE', true),

    /*
    |--------------------------------------------------------------------------
    | Slow-Query And Lazy-Loading Logging
    |--------------------------------------------------------------------------
    |
    | App\Observability\QueryLogging (0.24.0, spec §5). A query slower than
    | slow_query_ms is logged as `db.slow_query` (0 = off, today's default;
    | production sets 250 through the chart), and a request or job whose
    | queries add up to more than slow_request_queries_ms is logged once as
    | `db.slow_request_queries` while slow-query logging is on. With
    | log_lazy_loading, production logs `db.lazy_load` instead of loading
    | silently; outside production strict mode keeps throwing.
    |
    */

    'slow_query_ms' => (int) env('DB_SLOW_QUERY_MS', 0),

    'slow_request_queries_ms' => (int) env('DB_SLOW_REQUEST_QUERIES_MS', 1000),

    'log_lazy_loading' => (bool) env('DB_LOG_LAZY_LOADING', false),

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'konventix')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        // Every connection below gives up on a connect after
        // REDIS_CONNECT_TIMEOUT and on a reply after REDIS_READ_TIMEOUT
        // seconds. Unset, phpredis falls back to PHP's default_socket_timeout
        // (60 s): one unreachable Valkey then held each request, job and
        // health check for a minute before the retry budget even started.
        // The read timeout must stay above any blocking command on the
        // connection: the redis queue's `block_for` is null (config/queue.php,
        // no BLPOP — Horizon polls), nothing here subscribes, and Reverb's
        // scaling client has its own `timeout` (config/reverb.php), so 5 s
        // bounds a sick server without cutting off a healthy reply.
        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 5),
        ],

        // The `persistent` cache store (config/cache.php): idempotency replays,
        // maintenance mode, dedupe markers and quota counters. The same
        // noeviction server as `default`, but its own database, so a
        // `cache:clear persistent` (FLUSHDB) can never take the queues,
        // Horizon and the sessions on database 0 with it.
        'persistent' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_PERSISTENT_DB', '3'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 5),
        ],

        // The cache store (config/cache.php). The one connection that may
        // evict: nothing on it must outlive an LRU pass (spec §3).
        'cache' => [
            // Its own host when the deployment splits Valkey (0.24.0, spec §3); falls back to the shared one.
            // A URL outranks host and port, so the shared REDIS_URL only applies while no own host is set.
            'url' => env('REDIS_CACHE_URL', env('REDIS_CACHE_HOST') ? null : env('REDIS_URL')),
            'host' => env('REDIS_CACHE_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_CACHE_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_CACHE_DB', '1'),
            // One retry, not three: everything on this connection fails open
            // (Platform's CacheOutage), so a sick instance should cost a
            // request as little waiting as possible before it gives up.
            'max_retries' => env('REDIS_CACHE_MAX_RETRIES', 1),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 5),
        ],

        // Commerce's waiting room (ADR-0047 point 5, config/commerce.php).
        // Its own database, not the shared 'cache' one above: a rush's
        // sorted set and ticket hashes churn on their own cadence, and a
        // cache FLUSHDB (or the cache store's own eviction) must never
        // touch an active queue, nor the reverse.
        'waiting-room' => [
            // Its own host when the deployment splits Valkey (0.24.0, spec §3); falls back to the shared one.
            // A URL outranks host and port, so the shared REDIS_URL only applies while no own host is set.
            'url' => env('REDIS_WAITING_ROOM_URL', env('REDIS_WAITING_ROOM_HOST') ? null : env('REDIS_URL')),
            'host' => env('REDIS_WAITING_ROOM_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_WAITING_ROOM_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_WAITING_ROOM_DB', '2'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 5),
        ],

        // The Prometheus metrics registry (ObservabilityServiceProvider,
        // ADR-0059). promphp's RedisNg storage adapter keys everything
        // under its own 'konventix:metrics:' prefix and strips that back
        // off with ltrim() when it collects — a character-mask trim, not a
        // substring one, so it cannot cope with phpredis's own OPT_PREFIX
        // (the 'options.prefix' every other connection above inherits) on
        // top of it: the two prefixes collide and collection reads back
        // garbage or nothing. This connection carries none. Laravel's
        // PhpRedisConnector applies a connection-level 'prefix' last, after
        // the shared 'options.prefix', so setting it to '' here means no
        // OPT_PREFIX at all, regardless of REDIS_PREFIX.
        'metrics' => [
            // Its own host when the deployment splits Valkey (0.24.0, spec §3); falls back to the shared one.
            // A URL outranks host and port, so the shared REDIS_URL only applies while no own host is set.
            'url' => env('REDIS_METRICS_URL', env('REDIS_METRICS_HOST') ? null : env('REDIS_URL')),
            'host' => env('REDIS_METRICS_HOST', env('REDIS_HOST', '127.0.0.1')),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_METRICS_PORT', env('REDIS_PORT', '6379')),
            'database' => env('REDIS_METRICS_DB', env('REDIS_DB', '0')),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 5),
            'options' => ['prefix' => ''],
        ],

    ],

];
