<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Redis;

/**
 * The Valkey split (0.24.0, spec §3): each Redis connection may name its own
 * host, and with nothing set every connection keeps the shared one. What must
 * survive the cache instance's LRU eviction (cache locks, idempotency replays,
 * maintenance mode, dedupe markers, quota counters) stays on the noeviction
 * server: cache locks on `default`, the `persistent` store on a connection
 * and database of its own; the rate limiter follows the cache store, which
 * is the evictable one in a deployment.
 *
 * The config files are re-read with `require` so an env override set inside
 * a test is actually seen; `config()` holds what the application booted with.
 */
it('falls back to the shared redis host, port and url when no per-connection one is set', function (): void {
    $config = require base_path('config/database.php');

    foreach (['cache', 'waiting-room', 'metrics'] as $connection) {
        expect($config['redis'][$connection]['host'])->toBe($config['redis']['default']['host'])
            ->and($config['redis'][$connection]['port'])->toBe($config['redis']['default']['port'])
            ->and($config['redis'][$connection]['url'])->toBe($config['redis']['default']['url']);
    }

    expect($config['redis']['metrics']['database'])->toBe($config['redis']['default']['database']);
});

it('reads a per-connection host, port and database when one is set', function (): void {
    $overrides = [
        'REDIS_CACHE_HOST' => 'valkey-cache',
        'REDIS_CACHE_PORT' => '6380',
        'REDIS_WAITING_ROOM_HOST' => 'valkey-waiting-room',
        'REDIS_METRICS_HOST' => 'valkey-metrics',
        'REDIS_METRICS_DB' => '3',
    ];

    foreach ($overrides as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    try {
        $config = require base_path('config/database.php');

        expect($config['redis']['cache']['host'])->toBe('valkey-cache')
            ->and($config['redis']['cache']['port'])->toBe('6380')
            ->and($config['redis']['waiting-room']['host'])->toBe('valkey-waiting-room')
            ->and($config['redis']['metrics']['host'])->toBe('valkey-metrics')
            ->and($config['redis']['metrics']['database'])->toBe('3')
            ->and($config['redis']['default']['host'])->not->toBe('valkey-cache');
    } finally {
        foreach (array_keys($overrides) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }
});

it('drops the shared REDIS_URL for a connection that names its own host', function (): void {
    // A URL outranks host and port in Laravel's connector, so a shared one
    // would silently send the split connection back to the shared server.
    $overrides = [
        'REDIS_URL' => 'redis://valkey-shared:6379',
        'REDIS_CACHE_HOST' => 'valkey-cache',
        'REDIS_METRICS_HOST' => 'valkey-metrics',
    ];

    foreach ($overrides as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    try {
        $config = require base_path('config/database.php');

        expect($config['redis']['cache']['url'])->toBeNull()
            ->and($config['redis']['cache']['host'])->toBe('valkey-cache')
            ->and($config['redis']['metrics']['url'])->toBeNull()
            ->and($config['redis']['metrics']['host'])->toBe('valkey-metrics')
            // No own host: the shared URL still applies.
            ->and($config['redis']['waiting-room']['url'])->toBe('redis://valkey-shared:6379')
            ->and($config['redis']['default']['url'])->toBe('redis://valkey-shared:6379')
            ->and($config['redis']['persistent']['url'])->toBe('redis://valkey-shared:6379');
    } finally {
        foreach (array_keys($overrides) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    putenv('REDIS_CACHE_URL=redis://valkey-cache-by-url:6380');
    $_ENV['REDIS_CACHE_URL'] = $_SERVER['REDIS_CACHE_URL'] = 'redis://valkey-cache-by-url:6380';

    try {
        $config = require base_path('config/database.php');

        // An own URL wins, own host or not.
        expect($config['redis']['cache']['url'])->toBe('redis://valkey-cache-by-url:6380');
    } finally {
        putenv('REDIS_CACHE_URL');
        unset($_ENV['REDIS_CACHE_URL'], $_SERVER['REDIS_CACHE_URL']);
    }
});

it('keeps locks, idempotency and maintenance off the evictable cache instance', function (): void {
    expect(config('cache.stores.redis.connection'))->toBe('cache')
        ->and(config('cache.stores.redis.lock_connection'))->toBe('default')
        ->and(config('cache.stores.persistent.driver'))->toBe('redis')
        ->and(config('cache.stores.persistent.connection'))->toBe('persistent')
        ->and(config('cache.stores.persistent.lock_connection'))->toBe('persistent')
        // Its own prefix, so its keys never mix with the cache store's on a shared instance.
        ->and(config('cache.stores.persistent.prefix'))->not->toBe(config('cache.prefix'));
});

it('gives the persistent store a database of its own on the noeviction server', function (): void {
    $redis = config('database.redis');
    $persistent = $redis['persistent'];

    // The `default` server (noeviction), not the evictable cache one.
    foreach (['url', 'host', 'port', 'username', 'password'] as $key) {
        expect($persistent[$key])->toBe($redis['default'][$key]);
    }

    // A FLUSHDB of the persistent store (`cache:clear persistent`) must not
    // reach the queues, Horizon and sessions on `default`, nor any other
    // connection's database on the same server.
    $others = collect(['default', 'cache', 'waiting-room', 'metrics'])
        ->map(fn (string $name): string => (string) $redis[$name]['database']);

    expect((string) $persistent['database'])->toBe('3')
        ->and($others)->not->toContain((string) $persistent['database'])
        // Valkey and Redis ship 16 databases (0-15) unless `databases` is raised.
        ->and((int) $persistent['database'])->toBeLessThan(16);
});

it('names the persistent store in config for every module to read', function (): void {
    $previous = getenv('CACHE_PERSISTENT_STORE');
    putenv('CACHE_PERSISTENT_STORE');
    unset($_ENV['CACHE_PERSISTENT_STORE'], $_SERVER['CACHE_PERSISTENT_STORE']);

    try {
        $config = require base_path('config/cache.php');

        expect($config['persistent_store'])->toBe('persistent');
    } finally {
        if ($previous !== false) {
            putenv("CACHE_PERSISTENT_STORE={$previous}");
            $_ENV['CACHE_PERSISTENT_STORE'] = $_SERVER['CACHE_PERSISTENT_STORE'] = $previous;
        }
    }
});

it('lets every redis connection retry with backoff before it gives up', function (): void {
    // phpredis reconnects within this budget by itself (a Valkey restart
    // shorter than it goes unnoticed); past it, Laravel's PhpRedisConnection
    // swaps in a fresh client after the first "went away".
    foreach (['default', 'persistent', 'cache', 'waiting-room', 'metrics'] as $name) {
        $connection = config("database.redis.{$name}");

        expect((int) $connection['max_retries'])->toBeGreaterThan(0)
            ->and($connection['backoff_algorithm'])->toBe('decorrelated_jitter')
            ->and((int) $connection['backoff_base'])->toBeGreaterThan(0)
            ->and((int) $connection['backoff_cap'])->toBeGreaterThanOrEqual((int) $connection['backoff_base']);
    }
});

it('points the rate limiter at the cache store unless told otherwise', function (): void {
    $previous = getenv('CACHE_STORE');
    putenv('CACHE_STORE=redis');
    $_ENV['CACHE_STORE'] = 'redis';
    $_SERVER['CACHE_STORE'] = 'redis';

    try {
        $config = require base_path('config/cache.php');

        expect($config['limiter'])->toBe('redis');
    } finally {
        // Whatever the process had (phpunit.xml's value), for every later test.
        if ($previous === false) {
            putenv('CACHE_STORE');
            unset($_ENV['CACHE_STORE'], $_SERVER['CACHE_STORE']);
        } else {
            putenv("CACHE_STORE={$previous}");
            $_ENV['CACHE_STORE'] = $previous;
            $_SERVER['CACHE_STORE'] = $previous;
        }
    }

    expect(config('cache.limiter'))->toBe(config('cache.default'));
});

it('no longer issues a search_path SET on every postgres connect', function (): void {
    $config = require base_path('config/database.php');

    expect($config['connections']['pgsql'])->not->toHaveKey('search_path');
});

it('gives every redis connection a connect and a read timeout of seconds, above any blocking pop', function (): void {
    // Unset, phpredis waits default_socket_timeout (60 s) for an unreachable
    // or stalled Valkey. Option names are the ones PhpRedisConnector reads.
    foreach (['default', 'persistent', 'cache', 'waiting-room', 'metrics'] as $name) {
        $connection = config("database.redis.{$name}");

        expect($connection['timeout'])->toBeFloat()->toBeGreaterThan(0.0)->toBeLessThanOrEqual(5.0)
            ->and($connection['read_timeout'])->toBeFloat()->toBeGreaterThan(0.0)->toBeLessThanOrEqual(10.0)
            ->and($connection['read_timeout'])->toBeGreaterThanOrEqual($connection['timeout']);
    }

    // A blocking pop longer than the read timeout would fail every idle
    // poll with "read error on connection".
    $queue = config('queue.connections.redis');
    expect((float) ($queue['block_for'] ?? 0))->toBeLessThan(config("database.redis.{$queue['connection']}.read_timeout"));

    // The client really carries it.
    expect(Redis::connection('cache')->client()->getOption(\Redis::OPT_READ_TIMEOUT))
        ->toBe(config('database.redis.cache.read_timeout'));
});

it('reads the redis timeouts from the environment', function (): void {
    $overrides = ['REDIS_CONNECT_TIMEOUT' => '1.5', 'REDIS_READ_TIMEOUT' => '7'];

    foreach ($overrides as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        $config = require base_path('config/database.php');

        expect($config['redis']['default']['timeout'])->toBe(1.5)
            ->and($config['redis']['metrics']['read_timeout'])->toBe(7.0);
    } finally {
        foreach (array_keys($overrides) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }
});
