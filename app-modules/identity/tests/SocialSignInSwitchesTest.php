<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Konventix\Identity\Http\Controllers\SocialAuthController;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Models\User;
use Konventix\Identity\Social\SocialProviderSettings;

/**
 * #533 rules 2–5 in the flow: the redirect, the callback (re-checked,
 * because a switch can change while the person is at the provider) and the
 * completion step each ask `SocialProviderSettings`. Steam and Discord go
 * through the same controller, so most cases run for both. `switches*`
 * helper names are scoped to this file.
 */
function switchesSet(string $provider, array $values, ?string $brandId = null): void
{
    SocialProviderSetting::query()->updateOrCreate(['brand_id' => $brandId, 'provider' => $provider], $values);
    app(SocialProviderSettings::class)->forget();
}

function switchesCallback(object $test, string $provider, string $providerUserId): TestResponse
{
    return $provider === 'steam'
        ? identityCallbackFrom($test, $providerUserId)
        : identityDiscordCallback($test, $providerUserId);
}

function switchesLoginOff(string $provider): string
{
    return __('Signing in with :provider is not available at the moment. Log in with your email address and password, or reset your password.', ['provider' => ucfirst($provider)]);
}

function switchesNoAccount(string $provider, bool $withLinkHint): string
{
    $message = __('No account is connected to this :provider account yet.', ['provider' => ucfirst($provider)]);

    return $withLinkHint ? $message.' '.__('Log in and connect it under “Linked accounts”.') : $message;
}

dataset('switch providers', ['steam', 'discord']);

beforeEach(function (): void {
    identityEnableDiscord();
});

it('sends a guest to the provider only while log-in is on', function (string $provider): void {
    $this->get("http://localhost/auth/{$provider}/redirect")->assertRedirect();

    switchesSet($provider, ['login' => false]);

    $this->get("http://localhost/auth/{$provider}/redirect")->assertNotFound();
})->with('switch providers');

it('sends a signed-in person to the provider only while linking is on', function (string $provider): void {
    $this->actingAs(User::factory()->create());

    $this->get("http://localhost/auth/{$provider}/redirect")->assertRedirect();

    switchesSet($provider, ['link' => false]);

    $this->get("http://localhost/auth/{$provider}/redirect")->assertNotFound();
})->with('switch providers');

it('refuses a known identity while log-in is off, says why, and signs nobody in', function (string $provider): void {
    $user = User::factory()->create();
    SocialIdentity::factory()->for($user)->create(['provider' => $provider, 'provider_user_id' => '76561198000005301']);
    switchesSet($provider, ['login' => false]);

    switchesCallback($this, $provider, '76561198000005301')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesLoginOff($provider)]);

    expect(auth()->check())->toBeFalse();
})->with('switch providers');

it('turns an unknown identity away while sign-up is off, pointing at linking when that is on', function (string $provider): void {
    switchesSet($provider, ['signup' => false]);

    switchesCallback($this, $provider, '76561198000005302')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesNoAccount($provider, withLinkHint: true)]);

    expect(session()->has(SocialAuthController::PENDING_SESSION_KEY))->toBeFalse();
})->with('switch providers');

it('leaves out the linking hint while linking is off too', function (string $provider): void {
    switchesSet($provider, ['signup' => false, 'link' => false]);

    switchesCallback($this, $provider, '76561198000005303')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesNoAccount($provider, withLinkHint: false)]);
})->with('switch providers');

it('lets closed sign-ups still win over a sign-up switch that is on', function (): void {
    config(['platform.signups.enabled' => false]);

    identityCallbackFrom($this, '76561198000005304')->assertRedirect(route('social.complete', ['provider' => 'steam']));

    $this->get('http://localhost/auth/steam/complete')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('Sign-up is closed at the moment. If you already have an account, log in here.')]);
});

it('refuses a link while linking is off and links nothing', function (string $provider): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    switchesSet($provider, ['link' => false]);

    switchesCallback($this, $provider, '76561198000005305')
        ->assertRedirect(route('linked-accounts.edit'))
        ->assertSessionHasErrors(['provider' => __('Connecting a :provider account is not available at the moment.', ['provider' => ucfirst($provider)])]);

    expect($user->socialIdentities()->count())->toBe(0);
})->with('switch providers');

it('re-checks at the callback: log-in switched off after the redirect is refused', function (string $provider): void {
    $user = User::factory()->create();
    SocialIdentity::factory()->for($user)->create(['provider' => $provider, 'provider_user_id' => '76561198000005306']);

    $this->get("http://localhost/auth/{$provider}/redirect")->assertRedirect();
    switchesSet($provider, ['login' => false]);

    switchesCallback($this, $provider, '76561198000005306')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesLoginOff($provider)]);

    expect(auth()->check())->toBeFalse();
})->with('switch providers');

it('re-checks at completion: sign-up switched off after the callback creates nobody', function (): void {
    identityCallbackFrom($this, '76561198000005307')->assertRedirect(route('social.complete', ['provider' => 'steam']));
    $pending = session(SocialAuthController::PENDING_SESSION_KEY);
    switchesSet('steam', ['signup' => false]);

    $this->get('http://localhost/auth/steam/complete')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesNoAccount('steam', withLinkHint: true)]);

    expect(session()->has(SocialAuthController::PENDING_SESSION_KEY))->toBeFalse();

    $this->withSession([SocialAuthController::PENDING_SESSION_KEY => $pending])
        ->post('http://localhost/auth/steam/complete', [
            'name' => 'Ada Lovelace',
            'username' => 'ada-switches',
            'email' => 'ada-switches@example.test',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesNoAccount('steam', withLinkHint: true)]);

    expect(User::query()->where('email', 'ada-switches@example.test')->exists())->toBeFalse()
        ->and(auth()->check())->toBeFalse();
});

it('refuses completion while log-in is off, since sign-up implies log-in', function (string $method): void {
    identityCallbackFrom($this, '76561198000005308')->assertRedirect(route('social.complete', ['provider' => 'steam']));
    $pending = session(SocialAuthController::PENDING_SESSION_KEY);
    switchesSet('steam', ['login' => false, 'signup' => true]);

    $response = $this->withSession([SocialAuthController::PENDING_SESSION_KEY => $pending])
        ->{$method}('http://localhost/auth/steam/complete', $method === 'post' ? [
            'name' => 'Ada Lovelace',
            'username' => 'ada-loginoff',
            'email' => 'ada-loginoff@example.test',
        ] : []);

    $response->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesNoAccount('steam', withLinkHint: true)]);

    expect(User::query()->where('email', 'ada-loginoff@example.test')->exists())->toBeFalse()
        ->and(auth()->check())->toBeFalse();
})->with(['get', 'post']);

it('checks the switch before the handshake: a forged assertion with log-in off gets the switch message', function (string $provider): void {
    switchesSet($provider, ['login' => false]);

    $this->get("http://localhost/auth/{$provider}/callback?openid_mode=id_res&error=access_denied")
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => switchesLoginOff($provider)]);
})->with('switch providers');

it('uses the operator values on the console host and the brand override on the brand', function (): void {
    $brand = $this->withBrand();
    instanceOperator()->forceFill(['admin_host' => 'admin.switches.test'])->save();
    switchesSet('steam', ['login' => true]);
    switchesSet('steam', ['login' => false], (string) $brand->getKey());

    // Both directions, so a console host that answered 404 for every social
    // route could not pass this by accident.
    $this->get('http://localhost/auth/steam/redirect')->assertNotFound();
    $this->get('http://admin.switches.test/auth/steam/redirect')->assertRedirect();

    switchesSet('steam', ['login' => false]);
    switchesSet('steam', ['login' => true], (string) $brand->getKey());

    $this->get('http://localhost/auth/steam/redirect')->assertRedirect();
    $this->get('http://admin.switches.test/auth/steam/redirect')->assertNotFound();
});

it('keeps an unavailable Discord off even where every switch says on', function (): void {
    $brand = $this->withBrand();
    config(['services.discord.client_secret' => null]);
    switchesSet('discord', ['login' => true, 'signup' => true, 'link' => true]);
    switchesSet('discord', ['login' => true], (string) $brand->getKey());

    $this->get('http://localhost/auth/discord/redirect')->assertNotFound();
});
