<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Models\User;
use Konventix\Identity\Social\SocialProviderSettings;

/**
 * #533: the pages render what `SocialProviderSettings::offered()` says for
 * the request's brand — no hard-coded provider. The login page shows log-in
 * offers; Linked accounts shows link offers plus everything already linked.
 */
function pagesOffer(string $provider, bool $signup = true, bool $login = true, bool $link = true): array
{
    return ['provider' => $provider, 'label' => ucfirst($provider), 'signup' => $signup, 'login' => $login, 'link' => $link];
}

it('offers exactly the providers whose log-in is on, on the login page', function (): void {
    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/Login')->where('socialProviders', [pagesOffer('steam')]));

    identityEnableDiscord();
    $this->app->forgetScopedInstances();

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', [pagesOffer('steam'), pagesOffer('discord')]));

    SocialProviderSetting::factory()->create(['provider' => 'steam', 'login' => false]);
    $this->app->forgetScopedInstances();

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', [pagesOffer('discord')]));
});

it('shows the console login page the operator values, not a brand override', function (): void {
    $brand = $this->withBrand();
    instanceOperator()->forceFill(['admin_host' => 'admin.pages.test'])->save();
    SocialProviderSetting::factory()->forBrand((string) $brand->getKey())->create(['provider' => 'steam', 'login' => false]);

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', []));

    $this->app->forgetScopedInstances();

    $this->get('http://admin.pages.test/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', [pagesOffer('steam')]));
});

it('lists on Linked accounts the providers that may be linked', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('http://localhost/settings/linked-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts', 1)
            ->where('accounts.0.provider', 'steam')
            ->where('accounts.0.canLink', true));

    identityEnableDiscord();
    $this->app->forgetScopedInstances();

    $this->actingAs($user)->get('http://localhost/settings/linked-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts', 2)
            ->where('accounts.1.provider', 'discord')
            ->where('accounts.1.canLink', true));
});

it('keeps a linked identity listed and removable, without Connect, once linking is off', function (): void {
    $user = User::factory()->create();
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'link' => false]);

    $this->actingAs($user)->get('http://localhost/settings/linked-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('accounts', 1)
            ->where('accounts.0.linked', true)
            ->where('accounts.0.canLink', false)
            ->where('accounts.0.canUnlink', true));

    $this->actingAs($user)->delete('http://localhost/settings/linked-accounts/steam')->assertRedirect();

    expect($user->socialIdentities()->count())->toBe(0);

    $this->app->forgetScopedInstances();

    $this->actingAs($user)->get('http://localhost/settings/linked-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('accounts', 0));
});

it('pre-fills the address Discord asserted on the completion page', function (): void {
    identityEnableDiscord();

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup([
        'provider' => 'discord',
        'providerUserId' => '80351110224678920',
        'nickname' => 'Ada L.',
        'email' => 'ada@discord.test',
    ])])
        ->get('http://localhost/auth/discord/complete')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/CompleteSocialSignup')
            ->where('suggestedName', 'Ada L.')
            ->where('suggestedEmail', 'ada@discord.test'));

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
        ->get('http://localhost/auth/steam/complete')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('suggestedEmail', null));
});

it('keeps Discord off the offer until its client pair exists, and on it once it does (#533)', function (): void {
    config(['identity.social.providers.discord' => ['signup' => true, 'login' => true, 'link' => true]]);

    $providers = fn (): array => array_column(app(SocialProviderSettings::class)->offered(null), 'provider');

    expect($providers())->toBe(['steam']);

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', [pagesOffer('steam')]));

    config(['services.discord.client_id' => 'discord-env-client', 'services.discord.client_secret' => 'discord-env-secret']);
    $this->app->forgetScopedInstances();

    expect($providers())->toBe(['steam', 'discord']);

    $this->get('http://localhost/login')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('socialProviders', [pagesOffer('steam'), pagesOffer('discord')]));
});

it('lists nothing on Linked accounts when no provider is linked or linkable (#533)', function (): void {
    SocialProviderSetting::factory()->create(['provider' => 'steam', 'link' => false]);

    $this->actingAs(User::factory()->create())->get('http://localhost/settings/linked-accounts')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('accounts', 0));
});
