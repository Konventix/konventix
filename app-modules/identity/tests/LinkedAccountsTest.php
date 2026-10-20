<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Inertia\Support\SessionKey;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\SocialIdentityUnlinked;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;

/**
 * The settings screen for the ways into an account that are not a password —
 * and the guard that stops somebody removing the last one.
 */
it('lists a linkable provider that is not linked yet, with its Connect flag', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => Hash::make('secret-password')]);

    $this->actingAs($user)
        ->get('http://localhost/settings/linked-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/LinkedAccounts')
            ->where('accounts.0.provider', 'steam')
            ->where('accounts.0.label', 'Steam')
            ->where('accounts.0.linked', false)
            ->where('accounts.0.providerUserId', null)
            ->where('accounts.0.profileUrl', null)
            ->where('hasPassword', true));
});

it('shows a linked provider with when it was connected', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => Hash::make('secret-password')]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam', 'nickname' => 'gaben']);

    $this->actingAs($user)
        ->get('http://localhost/settings/linked-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('accounts.0.linked', true)
            ->where('accounts.0.nickname', 'gaben')
            ->where('accounts.0.canUnlink', true));
});

it('disconnects a provider when the account has a password to fall back on', function (): void {
    $this->withBrand();
    Event::fake([SocialIdentityUnlinked::class]);

    $user = User::factory()->create(['password' => Hash::make('secret-password')]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);

    $this->actingAs($user)
        ->delete('http://localhost/settings/linked-accounts/steam')
        ->assertRedirect();

    expect($user->socialIdentities()->count())->toBe(0)
        // #560: the confirmation is a toast; a `status` flash was never rendered.
        ->and(session(SessionKey::FLASH_DATA)['toast'] ?? null)->toBe(['type' => 'success', 'message' => __('Account unlinked.')]);

    Event::assertDispatched(SocialIdentityUnlinked::class);
});

/**
 * The guard this Action exists for. Password reset delivers to an address the
 * person can no longer prove they own by signing in, so an account that loses
 * its only login is lost permanently — not merely inconvenienced.
 */
it('refuses to remove the only way into an account', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);

    $this->actingAs($user)
        ->delete('http://localhost/settings/linked-accounts/steam')
        ->assertSessionHasErrors('provider');

    expect($user->socialIdentities()->count())->toBe(1);
});

it('tells the page the only way in cannot be removed', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);

    $this->actingAs($user)
        ->get('http://localhost/settings/linked-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('accounts.0.linked', true)
            ->where('accounts.0.canUnlink', false)
            ->where('hasPassword', false));
});

/**
 * The rule is "no way in left", not "no password" — a passwordless account
 * holding two identities may drop one.
 */
it('allows a passwordless account holding two identities to drop one', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'imaginary']);

    $this->actingAs($user)
        ->delete('http://localhost/settings/linked-accounts/steam')
        ->assertRedirect();

    expect($user->socialIdentities()->count())->toBe(1);
});

/**
 * #349: an identity without a nickname (an Eventula import, or a login from
 * before the nickname was copied) used to read only "Connected", so nobody
 * could tell *which* Steam account was attached. The page now shows the
 * SteamID64 and links the public profile. It is the account holder's own
 * identifier, shown to them alone on their own settings page.
 */
it('names a linked Steam account by its SteamID64 and links its profile', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => Hash::make('secret-password')]);
    SocialIdentity::factory()->for($user)->create([
        'provider' => 'steam',
        'provider_user_id' => '76561198000000777',
        'nickname' => null,
    ]);

    $this->actingAs($user)
        ->get('http://localhost/settings/linked-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('accounts.0.linked', true)
            ->where('accounts.0.nickname', null)
            ->where('accounts.0.providerUserId', '76561198000000777')
            // Steam's public profile of a SteamID64 is
            // https://steamcommunity.com/profiles/ followed by the id itself.
            ->where('accounts.0.profileUrl', 'https://steamcommunity.com/profiles/76561198000000777'));
});

/**
 * Bugfix round 2026-09-21, Task 13: a `provider` error is flashed by a
 * redirect — the Steam callback's "already linked" refusal (covered end to
 * end in `SocialLoginTest`) and the unlink guard alike — with no form on
 * this page behind it, so the page reads it off the page props. It used to
 * render only inside the disconnect form of an already-linked provider —
 * which, for the person whose link was just refused, is never. Driven here
 * through the unlink guard because it is the one refusal a plain request
 * can provoke without a Steam round trip.
 */
it('renders a flashed provider error at page level', function (): void {
    $this->withBrand();

    $user = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);

    $this->actingAs($user)
        ->delete('http://localhost/settings/linked-accounts/steam')
        ->assertRedirect();

    // The page is fetched before any session assertion from the test side
    // (see `SocialLoginTest` for why that order matters).
    $response = $this->get('http://localhost/settings/linked-accounts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/LinkedAccounts')
            ->where('accounts.0.linked', true)
            ->where('accounts.0.canUnlink', false)
            ->where('errors.provider', fn (string $message): bool => $message !== ''));

    // And it reaches the rendered document, not only the props.
    $message = $response->inertiaPage()['props']['errors']['provider'];

    expect($response->getContent())->toContain(e($message));
});

it('confirms a newly linked account with a toast on the linked-accounts page (#560)', function (): void {
    $this->withBrand();
    Event::fake([SocialIdentityLinked::class]);

    $user = User::factory()->create();
    $this->actingAs($user);

    identityCallbackFrom($this, '76561198000000560')
        ->assertRedirect(route('linked-accounts.edit'));

    expect($user->socialIdentities()->where('provider_user_id', '76561198000000560')->exists())->toBeTrue()
        ->and(session(SessionKey::FLASH_DATA)['toast'] ?? null)->toBe(['type' => 'success', 'message' => __('Account linked.')]);
});
