<?php

declare(strict_types=1);

/**
 * The Valkey split (0.24.0, spec §3): each Redis connection may name its own
 * host, and with nothing set every connection keeps the shared one. What must
 * survive the cache instance's LRU eviction (cache locks, idempotency replays,
 * maintenance mode) stays on the `default` connection; the rate limiter
 * follows the cache store, which is the evictable one in a deployment.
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

it('keeps locks, idempotency and maintenance off the evictable cache instance', function (): void {
    expect(config('cache.stores.redis.connection'))->toBe('cache')
        ->and(config('cache.stores.redis.lock_connection'))->toBe('default')
        ->and(config('cache.stores.persistent.driver'))->toBe('redis')
        ->and(config('cache.stores.persistent.connection'))->toBe('default')
        ->and(config('cache.stores.persistent.lock_connection'))->toBe('default')
        // Its own prefix, so its keys never mix with the cache store's on a shared instance.
        ->and(config('cache.stores.persistent.prefix'))->not->toBe(config('cache.prefix'));
});

it('points the rate limiter at the cache store unless told otherwise', function (): void {
    putenv('CACHE_STORE=redis');
    $_ENV['CACHE_STORE'] = 'redis';
    $_SERVER['CACHE_STORE'] = 'redis';

    try {
        $config = require base_path('config/cache.php');

        expect($config['limiter'])->toBe('redis');
    } finally {
        // phpunit.xml's value, restored for every later test in this process.
        putenv('CACHE_STORE=array');
        $_ENV['CACHE_STORE'] = 'array';
        $_SERVER['CACHE_STORE'] = 'array';
    }

    expect(config('cache.limiter'))->toBe(config('cache.default'));
});

it('no longer issues a search_path SET on every postgres connect', function (): void {
    $config = require base_path('config/database.php');

    expect($config['connections']['pgsql'])->not->toHaveKey('search_path');
});
