<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Platform\Caching\CacheOutage;

beforeEach(function (): void {
    CacheOutage::reset();
    config(['cache.stores.brand-hardening' => ['driver' => 'array', 'serialize' => true], 'cache.brand_store' => 'brand-hardening']);
    RestrictApiHost::flush();
});

afterEach(function (): void {
    CacheOutage::reset();
    RestrictApiHost::flush();
});

/** The api_tokens lookups a callback caused. */
function tokenLookups(Closure $callback): int
{
    $count = 0;
    DB::listen(function ($query) use (&$count): void {
        if (str_contains($query->sql, 'from "api_tokens"')) {
            $count++;
        }
    });

    $callback();

    return $count;
}

it('refuses an address that keeps sending unknown tokens before it looks the token up', function (): void {
    config(['extensibility.api.auth_failures_per_minute' => 3]);
    RateLimiter::clear('api-auth-failures:127.0.0.1');
    apiTokenFor(['platform.view-brands']);

    foreach (range(1, 3) as $_) {
        $this->getJson(apiUrl('me'), apiHeaders('kvx_wrong'))->assertStatus(401);
    }

    $lookups = tokenLookups(function (): void {
        $this->getJson(apiUrl('me'), apiHeaders('kvx_wrong'))
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('RateLimit-Reset')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'rate_limited');
    });

    expect($lookups)->toBe(0);
});

it('never counts a request that authenticates, however many an import run sends', function (): void {
    config(['extensibility.api.auth_failures_per_minute' => 2]);
    RateLimiter::clear('api-auth-failures:127.0.0.1');
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    foreach (range(1, 6) as $_) {
        $this->getJson(apiUrl('me'), apiHeaders($secret))->assertOk();
    }

    // The slate is clean: a first wrong token is still a plain 401.
    $this->getJson(apiUrl('me'), apiHeaders('kvx_wrong'))->assertStatus(401);
});

it('remembers that the api host set could not be loaded instead of retrying on every request', function (): void {
    $calls = 0;
    RestrictApiHost::flush(function () use (&$calls): array {
        $calls++;

        throw new RuntimeException('database down');
    });

    foreach (range(1, 4) as $_) {
        $this->get('http://localhost/up')->assertOk();
    }

    expect($calls)->toBe(1);
});

it('answers a wrong method with fixed copy and the Allow header, not the framework text', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->postJson(apiUrl('me'), [], apiHeaders($secret))
        ->assertStatus(405)
        ->assertHeader('Allow')
        ->assertJsonPath('code', 'http_405')
        ->assertJsonPath('detail', 'Method not allowed.');
});
