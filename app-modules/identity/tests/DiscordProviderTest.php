<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Testing\TestResponse;
use Konventix\Identity\Enums\SocialAction;
use Konventix\Identity\Http\Controllers\SocialAuthController;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Models\User;
use Konventix\Identity\Social\DiscordProvider;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Models\Brand;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Discord\Provider as DiscordDriver;

/**
 * #533: Discord as the second driver — OAuth 2.0 with Socialite's
 * session-bound `state`, scopes `identify email`, the callback of the host
 * the person came from, and the client pair from the resolver on every
 * request (.ai/rules/social.md). `discord*` helper names are scoped to this
 * file.
 *
 * @return array<string, string>
 */
function discordRedirectQuery(TestResponse $response): array
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    /** @var array<string, string> $query */
    return $query;
}

it('is registered beside Steam and answers the contract', function (): void {
    $discord = app(SocialProviderRegistry::class)->get('discord');

    expect($discord)->toBeInstanceOf(DiscordProvider::class)
        ->and($discord->label())->toBe('Discord')
        ->and($discord->requiredCredentials())->toBe(['client_id', 'client_secret'])
        ->and($discord->callbackUrlLimit())->toBe(10)
        ->and($discord->profileUrl('80351110224678912'))->toBe('https://discord.com/users/80351110224678912');
});

it('is unavailable, and so off everywhere, until a client id and secret resolve', function (): void {
    config(['identity.social.providers.discord' => ['signup' => true, 'login' => true, 'link' => true]]);
    $settings = fn (): SocialProviderSettings => tap(app(SocialProviderSettings::class))->forget();

    expect($settings()->available('discord'))->toBeFalse()
        ->and($settings()->missingCredentials('discord'))->toBe(['client_id', 'client_secret'])
        ->and($settings()->allows('discord', SocialAction::Login))->toBeFalse();

    config(['services.discord.client_id' => 'discord-env-client']);

    expect($settings()->missingCredentials('discord'))->toBe(['client_secret']);

    SocialProviderSetting::factory()->provider('discord')->create(['client_secret' => 'discord-db-secret']);

    expect($settings()->available('discord'))->toBeTrue()
        ->and($settings()->allows('discord', SocialAction::Login))->toBeTrue();
});

it('sends people to Discord with the resolved client id, both scopes, a state and the callback of their host', function (): void {
    identityEnableDiscord();

    $response = $this->get('http://localhost/auth/discord/redirect')->assertRedirect();
    $query = discordRedirectQuery($response);

    expect((string) $response->headers->get('Location'))->toStartWith('https://discord.com/')
        ->and($query['client_id'])->toBe('discord-env-client')
        ->and($query['scope'])->toBe('identify email')
        ->and($query['response_type'])->toBe('code')
        ->and($query['redirect_uri'])->toBe('http://localhost/auth/discord/callback')
        ->and($query['state'])->not->toBe('')
        ->and($query['state'])->toBe(session('state'));
});

it('builds the callback from each request host, although Socialite caches the driver', function (): void {
    identityEnableDiscord();
    Brand::factory()->withDomain('b.discord.test')->create();

    $first = discordRedirectQuery($this->get('http://localhost/auth/discord/redirect'));
    $driver = app(Factory::class)->driver('discord');
    $second = discordRedirectQuery($this->get('http://b.discord.test/auth/discord/redirect'));

    expect(app(Factory::class)->driver('discord'))->toBe($driver)
        ->and($first['redirect_uri'])->toBe('http://localhost/auth/discord/callback')
        ->and($second['redirect_uri'])->toBe('http://b.discord.test/auth/discord/callback');
});

it('uses a client id saved in the console on the very next request', function (): void {
    identityEnableDiscord();

    expect(discordRedirectQuery($this->get('http://localhost/auth/discord/redirect'))['client_id'])->toBe('discord-env-client');

    SocialProviderSetting::factory()->provider('discord')->create(['client_id' => 'discord-db-client', 'client_secret' => 'discord-db-secret']);
    $this->app->forgetScopedInstances();

    expect(discordRedirectQuery($this->get('http://localhost/auth/discord/redirect'))['client_id'])->toBe('discord-db-client');
});

it('reads global_name, then username, the avatar and the address Discord asserts', function (): void {
    identityEnableDiscord();

    identityDiscordCallback($this, '80351110224678912')->assertRedirect(route('social.complete', ['provider' => 'discord']));

    expect(session(SocialAuthController::PENDING_SESSION_KEY))->toMatchArray([
        'provider' => 'discord',
        'providerUserId' => '80351110224678912',
        'nickname' => 'Ada L.',
        'avatarUrl' => 'https://cdn.discordapp.com/avatars/80351110224678912/a1b2c3.png',
        'email' => 'ada@discord.test',
    ]);

    session()->forget(SocialAuthController::PENDING_SESSION_KEY);
    identityDiscordCallback($this, '80351110224678913', globalName: null, username: 'grace_h');

    expect(session(SocialAuthController::PENDING_SESSION_KEY.'.nickname'))->toBe('grace_h');
});

it('carries no address when Discord asserts none', function (): void {
    identityEnableDiscord();

    identityDiscordCallback($this, '80351110224678914', email: null)->assertRedirect();

    expect(session(SocialAuthController::PENDING_SESSION_KEY.'.email'))->toBeNull();
});

it('refuses a callback the handshake did not survive, with the generic message', function (): void {
    identityEnableDiscord();
    Socialite::fake('discord', fn () => throw new InvalidStateException);

    $this->get('http://localhost/auth/discord/callback?code=x&state=y')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('That sign-in could not be completed. Please try again.')]);

    expect(session()->has(SocialAuthController::PENDING_SESSION_KEY))->toBeFalse();
});

it('refuses an identifier that is not a Discord snowflake', function (): void {
    identityEnableDiscord();

    identityDiscordCallback($this, 'not-a-snowflake')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    expect(session()->has(SocialAuthController::PENDING_SESSION_KEY))->toBeFalse();
});

it('answers a declined consent with the generic refusal, never a 500', function (): void {
    identityEnableDiscord();

    // No fake: the real driver sees no `state` in the session.
    $this->get('http://localhost/auth/discord/callback?error=access_denied&error_description=The+resource+owner+denied')
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => __('That sign-in could not be completed. Please try again.')]);
});

it('sends a signed-in person who declines consent back to Linked accounts', function (): void {
    identityEnableDiscord();
    $this->actingAs(User::factory()->create());

    $this->get('http://localhost/auth/discord/callback?error=access_denied&error_description=The+resource+owner+denied')
        ->assertRedirect(route('linked-accounts.edit'))
        ->assertSessionHasErrors(['provider' => __('That sign-in could not be completed. Please try again.')]);
});

it('links Discord for a signed-in person through the same callback', function (): void {
    identityEnableDiscord();
    $user = User::factory()->create();
    $this->actingAs($user);

    identityDiscordCallback($this, '80351110224678915')->assertRedirect(route('linked-accounts.edit'));

    $identity = $user->socialIdentities()->where('provider', 'discord')->sole();
    expect($identity->provider_user_id)->toBe('80351110224678915')
        ->and($identity->nickname)->toBe('Ada L.');
});

it('still knows the Discord driver on a factory resolved after Octane flushed it', function (): void {
    app(Factory::class)->driver('discord');
    app()->forgetInstance(Factory::class);

    expect(app(Factory::class)->driver('discord'))->toBeInstanceOf(DiscordDriver::class);
});

it('still knows the Discord driver on a factory the Octane sandbox resolved', function (): void {
    app(Factory::class)->driver('discord');

    $sandbox = clone app();
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    $sandbox->forgetInstance(Factory::class);

    expect($sandbox->make(Factory::class)->driver('discord'))->toBeInstanceOf(DiscordDriver::class);
});
