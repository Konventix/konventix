<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #533: The Sign-in providers console page on the operator host, signed in through
 * the shared `identityConsoleAdmin()` helper (host `admin.console-admin.test`).
 */
const SIGN_IN_PAGE = 'http://admin.console-admin.test/admin/settings/sign-in';

it('shows one card per provider with availability, sources, switches, lock-out count and callbacks', function (): void {
    [, $admin] = identityConsoleAdmin();
    Brand::factory()->withDomain('sx31.console-admin.test')->create();
    config(['services.steam.client_secret' => 'env-steam-key']);
    $stuck = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($stuck)->create(['provider' => 'steam']);

    $this->actingAs($admin)->get(SIGN_IN_PAGE)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/settings/SignIn')
            ->has('providers', 2)
            ->where('providers.0.provider', 'steam')
            ->where('providers.0.available', true)
            ->where('providers.0.credentials', [['field' => 'api_key', 'secret' => true, 'source' => 'environment']])
            ->where('providers.0.switches.1', ['action' => 'login', 'stored' => null, 'inherited' => true, 'effective' => true, 'source' => 'config'])
            ->where('providers.0.providerOnlyAccounts', 1)
            ->where('providers.0.callbackUrls', [])
            ->where('providers.0.callbackUrlLimit', null)
            ->where('providers.1.provider', 'discord')
            ->where('providers.1.available', false)
            ->where('providers.1.missingCredentials', ['client_id', 'client_secret'])
            ->where('providers.1.callbackUrlLimit', 10)
            // A closure receives a Collection, not an array.
            ->where('providers.1.callbackUrls', fn ($urls): bool => collect($urls)->contains('https://sx31.console-admin.test/auth/discord/callback')
                && collect($urls)->contains('https://localhost/auth/discord/callback')
                && collect($urls)->last() === 'https://admin.console-admin.test/auth/discord/callback'));
});

it('never puts a credential into the page', function (): void {
    [, $admin] = identityConsoleAdmin();
    config(['services.discord.client_secret' => 'discord-env-secret']);
    SocialProviderSetting::factory()->provider('discord')->create(['client_id' => 'discord-db-client', 'client_secret' => 'discord-db-secret']);

    $response = $this->actingAs($admin)->get(SIGN_IN_PAGE)->assertOk();
    $page = (string) json_encode($response->viewData('page'));

    expect($page)->not->toContain('discord-db-secret')
        ->and($page)->not->toContain('discord-db-client')
        ->and($page)->not->toContain('discord-env-secret');
});

it('saves a card through the Action, audits it, and Remove brings the environment back', function (): void {
    [, $admin] = identityConsoleAdmin();
    config(['services.discord.client_id' => 'discord-env-client', 'services.discord.client_secret' => 'discord-env-secret']);

    $this->actingAs($admin)
        ->put(SIGN_IN_PAGE.'/discord', ['login' => true, 'signup' => true, 'link' => null, 'clientSecret' => 'discord-db-secret'])
        ->assertRedirect(SIGN_IN_PAGE);

    expect(SocialProviderSetting::query()->sole()->client_secret)->toBe('discord-db-secret')
        ->and(AuditLogEntry::query()->where('action', 'identity.social-provider-settings.saved')->sole()->actor_user_id)->toBe($admin->getKey());

    $this->app->forgetScopedInstances();
    $this->actingAs($admin)->get(SIGN_IN_PAGE)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('providers.1.available', true)
            ->where('providers.1.credentials.1', ['field' => 'client_secret', 'secret' => true, 'source' => 'database']));

    $this->actingAs($admin)
        ->put(SIGN_IN_PAGE.'/discord', ['login' => true, 'signup' => true, 'link' => null, 'clearClientSecret' => true])
        ->assertRedirect(SIGN_IN_PAGE);

    $this->app->forgetScopedInstances();
    $this->actingAs($admin)->get(SIGN_IN_PAGE)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('providers.1.credentials.1.source', 'environment'));
});

it('does not flash a rejected credential back into the session', function (): void {
    [, $admin] = identityConsoleAdmin();

    $this->actingAs($admin)
        ->put(SIGN_IN_PAGE.'/discord', ['login' => true, 'clientId' => 'discord-flash-client', 'clientSecret' => str_repeat('x', 1025)])
        ->assertSessionHasErrors('clientSecret');

    $old = (array) session()->get('_old_input', []);

    expect($old)->not->toHaveKey('clientSecret')
        ->and($old)->not->toHaveKey('clientId');
});

it('answers 404 for a provider nobody registered', function (): void {
    [, $admin] = identityConsoleAdmin();

    $this->actingAs($admin)->put(SIGN_IN_PAGE.'/google', ['login' => true])->assertNotFound();
});

it('refuses the page and the save without the capability, and refuses a brand admin', function (): void {
    [, $admin] = identityConsoleAdmin(['platform.access-admin']);

    $this->actingAs($admin)->get(SIGN_IN_PAGE)->assertForbidden();
    $this->actingAs($admin)->put(SIGN_IN_PAGE.'/steam', ['login' => false])->assertForbidden();

    $brandAdmin = brandConsoleUser($this->withBrand(), ['platform.access-admin', 'platform.view-brands']);

    $this->actingAs($brandAdmin)->get(SIGN_IN_PAGE)->assertForbidden();
    $this->actingAs($brandAdmin)->put(SIGN_IN_PAGE.'/steam', ['login' => false])->assertForbidden();

    expect(SocialProviderSetting::query()->count())->toBe(0);
});

it('lists the page in the console navigation only for those who may use it', function (): void {
    [, $admin] = identityConsoleAdmin();

    $this->actingAs($admin)->get('http://admin.console-admin.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.navigation', fn ($items): bool => collect($items)->contains('url', '/admin/settings/sign-in')));

    [, $other] = identityConsoleAdmin(['platform.access-admin']);

    $this->actingAs($other)->get('http://admin.console-admin.test/admin')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('admin.navigation', fn ($items): bool => ! collect($items)->contains('url', '/admin/settings/sign-in')));
});
