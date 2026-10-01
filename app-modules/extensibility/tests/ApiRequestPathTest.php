<?php

declare(strict_types=1);

use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Platform\Models\Brand;

beforeEach(fn () => RestrictApiHost::flush());
afterEach(fn () => RestrictApiHost::flush());

it('answers /v1/me for a valid token on the API host', function (): void {
    [, $token, $secret] = apiTokenFor(['platform.view-brands']);

    $this->getJson(apiUrl('me'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.id', $token->id)
        ->assertJsonPath('data.capabilities', ['platform.view-brands']);
});

it('refuses unknown, expired and revoked tokens with the same 401', function (): void {
    [, , $expired] = apiTokenFor(['platform.view-brands'], ['expires_at' => now()->subSecond()]);
    [, , $revoked] = apiTokenFor(['platform.view-brands'], ['revoked_at' => now()->subSecond()]);

    foreach (['kvx_'.str_repeat('a', 48), $expired, $revoked] as $secret) {
        $this->getJson(apiUrl('me'), apiHeaders($secret))
            ->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"')
            ->assertJsonPath('code', 'invalid_token');
    }
});

it('does not serve /v1 on the admin host or a brand host', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $brand = Brand::factory()->create();
    $brand->domains()->create(['host' => 'brand.api.test']);

    $this->getJson('https://admin.api.test/v1/me', apiHeaders($secret))->assertNotFound();
    $this->getJson('https://brand.api.test/v1/me', apiHeaders($secret))->assertNotFound();
});

it('serves no web page on the API host', function (): void {
    apiTokenFor(['platform.view-brands']);

    $this->get('https://api.api.test/')->assertNotFound();
    $this->get('https://api.api.test/login')->assertNotFound();
});

it('serves nothing but /v1 on the API host, and still serves it elsewhere', function (): void {
    apiTokenFor(['platform.view-brands']);

    $this->get('https://api.api.test/up')->assertNotFound();
    $this->get('https://api.api.test/health-json')->assertNotFound();
    $this->get('https://api.api.test/api/entrance/signing-keys')->assertNotFound();
    $this->postJson('https://api.api.test/api/commerce/webhooks/stripe')->assertNotFound();

    $this->get('https://admin.api.test/up')->assertOk();
    $this->get('http://localhost/up')->assertOk();
});

it('answers a bad token 401 even when the API is switched off', function (): void {
    [$operator] = apiTokenFor(['platform.view-brands']);
    $operator->forceFill(['api_enabled' => false])->save();

    $this->getJson(apiUrl('me'), apiHeaders('kvx_'.str_repeat('a', 48)))->assertStatus(401);
});

it('refuses with 403 when the operator switched the API off', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.view-brands']);
    $operator->forceFill(['api_enabled' => false])->save();

    $this->getJson(apiUrl('me'), apiHeaders($secret))->assertStatus(403)->assertJsonPath('code', 'api_disabled');
});

it('answers 406 when the client refuses JSON', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->get(apiUrl('me'), ['Authorization' => 'Bearer '.$secret, 'Accept' => 'text/html'])->assertStatus(406);
});

it('keeps each request to its own token and team in one process', function (): void {
    [, $first, $firstSecret] = apiTokenFor(['platform.view-brands']);
    [, $second, $secondSecret] = apiTokenFor(['platform.manage-brands']);

    $this->getJson(apiUrl('me'), apiHeaders($firstSecret))->assertJsonPath('data.id', $first->id)
        ->assertJsonPath('data.capabilities', ['platform.view-brands']);
    $this->getJson(apiUrl('me'), apiHeaders($secondSecret))->assertJsonPath('data.id', $second->id)
        ->assertJsonPath('data.capabilities', ['platform.manage-brands']);
    $this->getJson(apiUrl('me'))->assertStatus(401);
});

it('writes last_used_at at most once a minute', function (): void {
    [, $token, $secret] = apiTokenFor(['platform.view-brands']);
    $this->travelTo('2026-10-01 12:00:00');

    $this->getJson(apiUrl('me'), apiHeaders($secret));
    $this->travelTo('2026-10-01 12:00:30');
    $this->getJson(apiUrl('me'), apiHeaders($secret));

    expect($token->fresh()->last_used_at->toDateTimeString())->toBe('2026-10-01 12:00:00');
});

it('writes last_used_at again after more than a minute', function (): void {
    [, $token, $secret] = apiTokenFor(['platform.view-brands']);
    $this->travelTo('2026-10-01 12:00:00');
    $this->getJson(apiUrl('me'), apiHeaders($secret));
    $this->travelTo('2026-10-01 12:01:01');
    $this->getJson(apiUrl('me'), apiHeaders($secret));

    expect($token->fresh()->last_used_at->toDateTimeString())->toBe('2026-10-01 12:01:01');
});

it('keeps /up answering when the API host set cannot be loaded', function (): void {
    RestrictApiHost::flush(fn () => throw new RuntimeException('database down'));

    $this->get('http://localhost/up')->assertOk();
});

it('picks up a newly set api_host once the memo is flushed or expires', function (): void {
    $operator = instanceOperator();
    $operator->forceFill(['api_host' => null])->save();
    $this->get('https://later.api.test/up')->assertOk();

    $operator->forceFill(['api_host' => 'later.api.test'])->save();
    $this->get('https://later.api.test/up')->assertOk();

    $this->travelTo(now()->addSeconds(11));
    $this->get('https://later.api.test/up')->assertNotFound();
});

it('gives a brand host asking for /v1 its own plain 404, not an API problem document', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $brand = Brand::factory()->create();
    $brand->domains()->create(['host' => 'brand.api.test']);
    RestrictApiHost::flush();

    $response = $this->getJson('https://brand.api.test/v1/me', apiHeaders($secret))->assertNotFound();

    expect($response->headers->get('Content-Type'))->not->toContain('problem+json')
        ->and($response->json('code'))->toBeNull();
});
