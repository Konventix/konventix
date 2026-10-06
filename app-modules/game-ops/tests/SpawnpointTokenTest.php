<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointToken;
use Laravel\Telescope\Watchers\CacheWatcher;

/*
 * Authentik's client-credentials flow (guide §3): the service account's
 * username and app password ride along with the client id, the token is
 * cached until 60 s before it expires, and a changed secret is a new
 * cache key.
 */

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->connection = spawnpointConnection($this->brand);
});

it('asks Authentik with the service account and both scopes, then caches the token', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik()]);

    $tokens = app(SpawnpointToken::class);

    expect($tokens->token($this->connection))->toBe('token-1')
        ->and($tokens->token($this->connection))->toBe('token-1');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === SPAWNPOINT_TEST_TOKEN_URL
        && $request->method() === 'POST'
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'spawnpoint-client-id'
        && $request['username'] === 'spawnpoint-konventix'
        && $request['password'] === 'app-password-secret'
        && $request['scope'] === 'spawnpoint:leases spawnpoint:credentials');
});

it('marks the Authentik call as such and counts a refusal and an outage', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => Http::sequence()
        ->push(['error' => 'invalid_grant'], 400)
        ->pushFailedConnection('cURL error 7')]);
    $tokens = app(SpawnpointToken::class);

    foreach ([ProviderMisconfigured::class, ProviderUnavailable::class] as $exception) {
        expect(fn () => $tokens->token($this->connection))->toThrow($exception);
    }

    Http::assertSent(fn (Request $request): bool => $request->url() === SPAWNPOINT_TEST_TOKEN_URL
        && ($request->attributes()[GameOpsMetrics::PROVIDER_ATTRIBUTE] ?? null) === 'authentik');
    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_provider_calls_total{provider="authentik",outcome="client_error"} 1')
        ->toContain('konventix_game_ops_provider_calls_total{provider="authentik",outcome="unreachable"} 1');
});

it('fetches a new token after forget() and after the secrets change', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik()]);
    $tokens = app(SpawnpointToken::class);

    expect($tokens->token($this->connection))->toBe('token-1');

    $tokens->forget($this->connection);
    expect($tokens->token($this->connection))->toBe('token-2');

    $this->connection->forceFill(['secrets' => [...$this->connection->secrets, 'password' => 'rotated']])->save();
    expect($tokens->token($this->connection->refresh()))->toBe('token-3');
});

it('does not cache a token that expires within a minute', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik(expiresIn: 45)]);
    $tokens = app(SpawnpointToken::class);

    $tokens->token($this->connection);
    $tokens->token($this->connection);

    Http::assertSentCount(2);
});

it('treats refused credentials as misconfiguration without echoing them', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'password app-password-secret wrong'], 401)]);

    try {
        app(SpawnpointToken::class)->token($this->connection);
        $this->fail('Expected ProviderMisconfigured.');
    } catch (ProviderMisconfigured $e) {
        expect($e->getMessage())->toContain('401')
            ->not->toContain('app-password-secret')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('treats an Authentik outage as temporary', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => Http::response('upstream down', 503)]);

    expect(fn () => app(SpawnpointToken::class)->token($this->connection))->toThrow(ProviderUnavailable::class);
});

it('treats an unreachable Authentik as temporary and drops the transport message', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => Http::failedConnection('cURL error 7: password=app-password-secret')]);

    try {
        app(SpawnpointToken::class)->token($this->connection);
        $this->fail('Expected ProviderUnavailable.');
    } catch (ProviderUnavailable $e) {
        expect($e->getMessage())->not->toContain('app-password-secret')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('refuses a connection that lacks a credential before calling anyone', function (): void {
    Http::fake();
    $this->connection->forceFill(['secrets' => Arr::except($this->connection->secrets, ['username'])])->save();

    expect(fn () => app(SpawnpointToken::class)->token($this->connection->refresh()))->toThrow(ProviderMisconfigured::class);
    Http::assertNothingSent();
});

it('shares one connect timeout and never asks for less than a second', function (): void {
    config()->set('game-ops.http_timeout', 0);

    expect(SpawnpointToken::timeoutSeconds())->toBe(1)
        ->and(SpawnpointToken::CONNECT_TIMEOUT_SECONDS)->toBe(3);

    config()->set('game-ops.http_timeout', 25);

    expect(SpawnpointToken::timeoutSeconds())->toBe(25);
});

it('writes the token under a key Telescope\'s cache watcher hides', function (): void {
    Http::fake([SPAWNPOINT_TEST_TOKEN_URL => spawnpointFakeAuthentik()]);
    $keys = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
        $keys[] = $event->key;
    });

    app(SpawnpointToken::class)->token($this->connection);

    $hidden = config('telescope.watchers.'.CacheWatcher::class.'.hidden');
    $tokenKeys = array_values(array_filter($keys, static fn (string $key): bool => str_starts_with($key, SpawnpointToken::CACHE_PREFIX)));

    expect($tokenKeys)->not->toBeEmpty()
        ->and($hidden)->toContain(SpawnpointToken::CACHE_PREFIX.'*');

    foreach ($tokenKeys as $key) {
        expect(Str::is($hidden, $key))->toBeTrue();
    }
});
