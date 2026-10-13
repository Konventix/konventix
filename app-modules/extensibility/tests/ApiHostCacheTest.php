<?php

declare(strict_types=1);

use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Platform\Caching\CacheOutage;

beforeEach(function (): void {
    CacheOutage::reset();
    config(['cache.stores.brand-apihost' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-apihost']);
    RestrictApiHost::flush();
});

afterEach(function (): void {
    CacheOutage::reset();
    RestrictApiHost::flush();
});

it('reads the api host set from the database once and then from the cache', function (): void {
    instanceOperator()->forceFill(['api_host' => 'cached.api.test'])->save();

    $cold = queryBudgetQueries(fn () => $this->get('https://cached.api.test/up')->assertNotFound());
    $warm = queryBudgetQueries(fn () => $this->get('http://localhost/up')->assertOk());

    expect(implode("\n", $cold))->toContain('api_host')
        ->and(implode("\n", $warm))->not->toContain('api_host');
});

it('stops serving a removed api_host on the next request', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['api_host' => 'gone.api.test'])->save();
    $this->get('https://gone.api.test/up')->assertNotFound();

    $operator->forceFill(['api_host' => null])->save();

    $this->get('https://gone.api.test/up')->assertOk();
});

it('keeps /up answering when the cache instance is unreachable', function (): void {
    config([
        'database.redis.api-host-outage' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 0.5, 'read_timeout' => 0.5, 'max_retries' => 0],
        'cache.stores.api-host-outage' => ['driver' => 'redis', 'connection' => 'api-host-outage', 'lock_connection' => 'api-host-outage'],
        'cache.brand_store' => 'api-host-outage',
    ]);
    app()->forgetScopedInstances();

    $this->get('http://localhost/up')->assertOk();
});

it('keeps /up answering when neither the cache nor the database can answer', function (): void {
    config([
        'database.redis.api-host-outage' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 0.5, 'read_timeout' => 0.5, 'max_retries' => 0],
        'cache.stores.api-host-outage' => ['driver' => 'redis', 'connection' => 'api-host-outage', 'lock_connection' => 'api-host-outage'],
        'cache.brand_store' => 'api-host-outage',
    ]);
    app()->forgetScopedInstances();
    RestrictApiHost::flush(fn () => throw new RuntimeException('database down'));

    $this->get('http://localhost/up')->assertOk();
});

it('answers a probe addressed by IP without reading the api host set', function (): void {
    $loaded = false;
    RestrictApiHost::flush(function () use (&$loaded): array {
        $loaded = true;

        return [];
    });

    $this->get('http://10.1.2.3/up')->assertOk();

    expect($loaded)->toBeFalse();
});
