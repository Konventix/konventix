<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Identity\Actions\CompleteSocialSignup;
use Konventix\Identity\Actions\LinkSocialIdentity;
use Konventix\Identity\Actions\ResetProfileFields;
use Konventix\Identity\Actions\UnlinkSocialIdentity;
use Konventix\Identity\Data\CompleteSocialSignupData;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\KnownSocialIdentityQuery;
use Konventix\Identity\Social\SocialIdentityData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;

/**
 * Step-5 R52/R53: a signed-in person links and unlinks only their own
 * account; the guest's sign-in lookup and sign-up completion run as named
 * system actors; the moderation reset runs as its listener's actor.
 */
it('refuses linking or unlinking a provider on somebody else\'s account', function (string $action, Closure $arguments): void {
    $victim = User::factory()->create();

    identityAssertDenied($action, ...$arguments($victim));
})->with([
    'link' => [LinkSocialIdentity::class, fn (User $victim): array => [$victim, SocialIdentityData::from(identityPendingSteamSignup())]],
    'unlink' => [UnlinkSocialIdentity::class, fn (User $victim): array => [$victim, 'steam']],
]);

it('refuses the sign-up completion and the profile-fields reset to a person', function (string $action, Closure $arguments): void {
    identityAssertDenied($action, ...$arguments());
})->with([
    'completion' => [CompleteSocialSignup::class, fn (): array => [
        CompleteSocialSignupData::from(['name' => 'Ada', 'username' => 'ada-x', 'email' => 'ada-x@example.test']),
        SocialIdentityData::from(identityPendingSteamSignup()),
    ]],
    'reset' => [ResetProfileFields::class, fn (): array => [User::factory()->create(), ['tagline'], 'brand-id']],
]);

it('records the link of a social sign-up under identity:social-signup', function (): void {
    $this->withBrand();

    $this->withSession(['identity.social.pending' => identityPendingSteamSignup()])
        ->post('http://localhost/auth/steam/complete', [
            'name' => 'Ada Lovelace',
            'username' => 'ada-lovelace',
            'email' => 'ada@example.test',
        ])->assertRedirect();

    $entry = DB::table('audit_log_entries')->where('action', 'identity.social-identity.linked')->sole();

    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('identity:social-signup');
});

it('finds a known provider identity for the guest lookup actor', function (): void {
    $user = User::factory()->create();
    app(ActionDispatcher::class)->as(Actor::system('identity:test'))
        ->dispatch(LinkSocialIdentity::class, $user, SocialIdentityData::from(identityPendingSteamSignup()));
    $pending = SocialIdentityData::from(identityPendingSteamSignup());

    $found = app(ActionDispatcher::class)->as(Actor::system('identity:social-sign-in'))
        ->query(KnownSocialIdentityQuery::class, $pending->provider, $pending->providerUserId)
        ->with('user')
        ->first();

    expect($found?->user?->getKey())->toBe($user->getKey());
});

it('resets profile fields under identity:profile-fields-reset', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create(['tagline' => 'Mine']);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);
    $actors = [];
    Event::listen(UserProfileUpdated::class, function () use (&$actors): void {
        $actors[] = app(ActorContext::class)->current()?->id;
    });

    event(new ProfileFieldsResetRequested((string) $user->getKey(), (string) $brand->getKey(), ['tagline'], (string) User::factory()->create()->getKey()));

    expect($user->fresh()->tagline)->toBeNull()
        ->and($actors)->toBe(['identity:profile-fields-reset']);
});

it('records the person who links a provider from Linked accounts', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))
        ->dispatch(LinkSocialIdentity::class, $user, SocialIdentityData::from(identityPendingSteamSignup()));

    $entry = DB::table('audit_log_entries')->where('action', 'identity.social-identity.linked')->sole();

    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_id)->toBe((string) $user->getKey())
        ->and($entry->subject_id)->toBe((string) $user->getKey());
});
