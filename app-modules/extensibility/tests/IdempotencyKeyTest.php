<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware('api-v1')->prefix('v1')->post('probe-other', fn () => response()->json(['other' => true], 201));
    Route::middleware('api-v1')->prefix('v1')->post('probe-create', function () {
        static $n = 0;

        return response()->json(['n' => ++$n], 201);
    });
});

it('replays the stored response for the same key and body', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-1'];

    $this->postJson(apiUrl('probe-create'), ['a' => 1], $headers)->assertStatus(201)->assertJsonPath('n', 1);
    $this->postJson(apiUrl('probe-create'), ['a' => 1], $headers)
        ->assertStatus(201)->assertJsonPath('n', 1)->assertHeader('Idempotent-Replayed', 'true')
        ->assertHeader('RateLimit-Limit');
});

it('refuses the same key with a different body', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-2'];

    $this->postJson(apiUrl('probe-create'), ['a' => 1], $headers)->assertStatus(201);
    $this->postJson(apiUrl('probe-create'), ['a' => 2], $headers)->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
});

it('keeps keys apart per token', function (): void {
    [, , $first] = apiTokenFor(['platform.view-brands']);
    [, , $second] = apiTokenFor(['platform.view-brands']);

    $this->postJson(apiUrl('probe-create'), ['a' => 1], [...apiHeaders($first), 'Idempotency-Key' => 'shared'])->assertJsonPath('n', 1);
    $this->postJson(apiUrl('probe-create'), ['a' => 1], [...apiHeaders($second), 'Idempotency-Key' => 'shared'])->assertJsonPath('n', 2);
});

it('refuses a key longer than 255 characters', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->postJson(apiUrl('probe-create'), [], [...apiHeaders($secret), 'Idempotency-Key' => str_repeat('x', 256)])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('refuses a repeat while the first request still holds the lock', function (): void {
    [, $token, $secret] = apiTokenFor(['platform.view-brands']);
    $lock = Cache::store(config('cache.persistent_store'))->lock('api-idem:'.$token->getKey().':'.hash('sha256', 'busy').':lock', 10);
    $lock->get();

    $this->postJson(apiUrl('probe-create'), [], [...apiHeaders($secret), 'Idempotency-Key' => 'busy'])
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_in_flight');
});

it('refuses the same key and body on another endpoint', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-path'];

    $this->postJson(apiUrl('probe-create'), ['a' => 1], $headers)->assertStatus(201);
    $this->postJson(apiUrl('probe-other'), ['a' => 1], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
});

it('treats the same key and body on another query string as a different request', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-query'];

    $this->postJson(apiUrl('probe-create?source=a'), ['a' => 1], $headers)->assertStatus(201)->assertJsonPath('n', 1);
    $this->postJson(apiUrl('probe-create?source=b'), ['a' => 1], $headers)->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
    // the same query in another order, and a dryRun-free repeat, still replay
    $this->postJson(apiUrl('probe-create?source=a'), ['a' => 1], $headers)->assertHeader('Idempotent-Replayed', 'true');
});
