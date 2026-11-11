<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Konventix\Platform\Captcha\AltchaChallenges;

/**
 * #770: the self-hosted ALTCHA verifier and the challenge endpoint.
 */
beforeEach(function (): void {
    config(['altcha.cost' => 10, 'altcha.max_number' => 40]);
});

it('issues a signed challenge without a session, a cookie or a cache header', function (): void {
    $response = $this->getJson('/captcha/challenge?purpose=signup')->assertOk();

    expect($response->json('parameters.algorithm'))->toBe('PBKDF2/SHA-256')
        ->and($response->json('parameters.data.purpose'))->toBe('signup')
        ->and($response->json('parameters.expiresAt'))->toBeGreaterThan(time())
        ->and($response->json('signature'))->toBeString()->not->toBeEmpty()
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('knows only the forms that ask for a challenge', function (): void {
    $this->getJson('/captcha/challenge')->assertNotFound();
    $this->getJson('/captcha/challenge?purpose=refund')->assertNotFound();
    $this->getJson('/captcha/challenge?purpose[]=signup')->assertNotFound();
});

it('throttles the challenge endpoint per address of origin', function (): void {
    config(['altcha.challenges_per_minute' => 3]);

    for ($i = 0; $i < 3; $i++) {
        $this->getJson('/captcha/challenge?purpose=signup')->assertOk();
    }

    $this->getJson('/captcha/challenge?purpose=signup')->assertStatus(429);
});

it('accepts a valid solution once', function (): void {
    $verifier = app(AltchaChallenges::class);
    $payload = altchaPayload();

    expect($verifier->verifyPayload($payload, 'signup'))->toBeTrue()
        ->and($verifier->verifyPayload($payload, 'signup'))->toBeFalse();
});

it('refuses a solution issued for another form', function (): void {
    expect(app(AltchaChallenges::class)->verifyPayload(altchaPayload('login'), 'signup'))->toBeFalse();
});

it('refuses an expired challenge', function (): void {
    // A challenge that left the server already past its expiry: the library
    // reads the wall clock itself, so the test issues it that way.
    config(['altcha.ttl_minutes' => -1 / 60]);
    $payload = altchaPayload();

    expect(app(AltchaChallenges::class)->verifyPayload($payload, 'signup'))->toBeFalse();
});

it('refuses a wrong solution, a forged signature and a rewritten challenge', function (): void {
    $verifier = app(AltchaChallenges::class);

    $wrongKey = altchaPayload(tamper: function (array $payload): array {
        $payload['solution']['derivedKey'] = str_repeat('0', 64);

        return $payload;
    });
    $forged = altchaPayload(tamper: function (array $payload): array {
        $payload['challenge']['signature'] = str_repeat('a', 64);

        return $payload;
    });
    $easier = altchaPayload(tamper: function (array $payload): array {
        $payload['challenge']['parameters']['cost'] = 1;

        return $payload;
    });
    $unsigned = altchaPayload(tamper: function (array $payload): array {
        unset($payload['challenge']['signature']);

        return $payload;
    });

    foreach ([$wrongKey, $forged, $easier, $unsigned] as $payload) {
        expect($verifier->verifyPayload($payload, 'signup'))->toBeFalse();
    }
});

it('refuses a payload that is not a payload', function (): void {
    $verifier = app(AltchaChallenges::class);

    foreach (['', 'not base64 !', base64_encode('nope'), base64_encode('[]'), base64_encode('{"challenge":1,"solution":2}')] as $payload) {
        expect($verifier->verifyPayload($payload, 'signup'))->toBeFalse();
    }
});

it('answers a request through the seam shape and refuses a non-string field', function (): void {
    $verifier = app(AltchaChallenges::class);

    expect($verifier->verify(request()->duplicate(['altcha' => altchaPayload()]), 'signup'))->toBeTrue()
        ->and($verifier->verify(request()->duplicate(['altcha' => ['x']]), 'signup'))->toBeFalse()
        ->and($verifier->verify(request()->duplicate([]), 'signup'))->toBeFalse();
});

it('never logs anything while it verifies, so no address can end up in a log', function (): void {
    Log::spy();

    $verifier = app(AltchaChallenges::class);
    $request = request()->duplicate(['altcha' => 'garbage', 'email' => 'someone@example.test']);

    $verifier->verify($request, 'signup');
    $verifier->verifyPayload(altchaPayload(), 'signup');

    foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
});

it('derives its keys from the application key and from nothing else', function (): void {
    $payload = altchaPayload();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

    expect(app(AltchaChallenges::class)->verifyPayload($payload, 'signup'))->toBeFalse();
});
