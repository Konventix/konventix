<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\Session;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Support\Models\SupportRequest;
use Laravel\Pennant\Feature;

/**
 * #800 part 1: the console's account page shows everything the person set,
 * how they sign in, what is linked and what they have done, read-only, inside
 * the viewer's reach and without a single secret. Host `admin.console-admin.test`
 * (`identityConsoleAdmin`); helpers are prefixed `userDetails*`.
 */
const USER_DETAILS_HOST = 'http://admin.console-admin.test/admin/users/';

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand}
 */
function userDetailsViewer(array $permissions = ['platform.access-admin', 'identity.view-users']): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'ud-'.Str::lower(Str::random(6))]);

    foreach (['commerce', 'support'] as $module) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName($module));
    }

    return [$admin, $brand];
}

function userDetailsMember(Brand $brand, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return $user;
}

it('shows the profile and the settings the person made', function (): void {
    [$admin, $brand] = userDetailsViewer();
    $user = userDetailsMember($brand, [
        'tagline' => 'Lag is a lifestyle',
        'status_emoji' => '🎮',
        'social_links' => ['steam' => 'lagger'],
        'profile_visibility' => ProfileVisibility::Internal,
        'listed_in_attendees' => true,
        'show_seat_publicly' => true,
        'locale' => 'de',
        'timezone' => null,
        'preferences' => ['emailNotifications' => false, 'consoleShortcuts' => false],
    ]);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.profile.tagline', 'Lag is a lifestyle')
            ->where('details.profile.statusEmoji', '🎮')
            ->where('details.profile.socialLinks.0.network', 'steam')
            ->where('details.profile.socialLinks.0.url', 'lagger')
            ->where('details.profile.profileVisibility', 'internal')
            ->where('details.profile.listedInAttendees', true)
            ->where('details.profile.showSeatPublicly', true)
            ->where('details.settings.locale', 'de')
            ->where('details.settings.timezone', null)
            ->where('details.settings.emailNotifications', false)
            ->where('details.settings.consoleShortcuts', false));
});

it('shows how the account signs in: password, two-factor, passkeys and sessions', function (): void {
    config()->set('session.driver', 'database');
    [$admin, $brand] = userDetailsViewer();
    $user = userDetailsMember($brand);
    $user->forceFill([
        'two_factor_secret' => encrypt('SECRETSECRETSECRET'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-one'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    Passkey::factory()->for($user)->named('Phone')->lastUsed()->create();
    Session::query()->create([
        'id' => 'details-session-id-0000000000000000000000',
        'user_id' => $user->getKey(),
        'ip_address' => '10.1.2.3',
        'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/130.0',
        'payload' => base64_encode(serialize([])),
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    $response = $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.security.passwordSet', true)
            ->where('details.security.twoFactorEnabled', true)
            ->where('details.security.twoFactorPending', false)
            ->has('details.security.passkeys', 1, fn (AssertableInertia $key) => $key
                ->where('name', 'Phone')
                ->etc())
            ->where('details.security.sessionsAvailable', true)
            ->has('details.security.sessions', 1, fn (AssertableInertia $session) => $session
                ->where('ipAddress', '10.1.2.3')
                ->where('device', fn (string $device): bool => str_contains($device, 'Firefox'))
                ->missing('id')
                ->etc()));

    // No secret travels: not the hash, not the 2FA secret, not the recovery codes, not the session id.
    $body = $response->getContent();
    expect($body)->not->toContain($user->password)
        ->and($body)->not->toContain('SECRETSECRET')
        ->and($body)->not->toContain('recovery-code-one')
        ->and($body)->not->toContain('details-session-id');
});

it('says honestly when a password is missing, a second factor is only started and sessions cannot be listed', function (): void {
    config()->set('session.driver', 'array');
    [$admin, $brand] = userDetailsViewer();
    $user = userDetailsMember($brand);
    $user->forceFill(['password' => null, 'two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => null])->save();

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.security.passwordSet', false)
            ->where('details.security.twoFactorEnabled', false)
            ->where('details.security.twoFactorPending', true)
            ->where('details.security.sessionsAvailable', false)
            ->where('details.security.sessions', []));
});

it('lists the linked social accounts with their provider ids and leaves the console identity to its own card', function (): void {
    [$admin, $brand] = userDetailsViewer();
    $user = userDetailsMember($brand);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam', 'provider_user_id' => '76561198000000001', 'nickname' => 'lagger']);
    SocialIdentity::factory()->for($user)->create(['provider' => 'oidc', 'provider_user_id' => 'https://idp.test/|sub']);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('details.linkedAccounts', 1, fn (AssertableInertia $account) => $account
                ->where('provider', 'steam')
                ->where('providerUserId', '76561198000000001')
                ->where('nickname', 'lagger')
                ->etc()));
});

it('counts what the person did, through each module\'s own Query and only within the viewer\'s reach', function (): void {
    [$admin, $brand] = userDetailsViewer(['platform.access-admin', 'identity.view-users', 'commerce.view-orders', 'support.view-requests']);
    $user = userDetailsMember($brand);
    $other = userDetailsMember($brand);

    app(BrandContext::class)->set($brand);
    Order::factory()->count(2)->create(['payer_user_id' => $user->getKey()]);
    Order::factory()->create(['payer_user_id' => $other->getKey()]);
    SupportRequest::factory()->create(['user_id' => $user->getKey()]);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.footprint', fn ($lines): bool => collect($lines)->pluck('count', 'key')->all() === ['orders' => 2, 'support-requests' => 1]));
});

it('leaves out the line of a module whose capability the viewer lacks, without a sign that it exists', function (): void {
    [$admin, $brand] = userDetailsViewer(['platform.access-admin', 'identity.view-users', 'commerce.view-orders']);
    $user = userDetailsMember($brand);

    app(BrandContext::class)->set($brand);
    Order::factory()->create(['payer_user_id' => $user->getKey()]);
    SupportRequest::factory()->create(['user_id' => $user->getKey()]);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.footprint', fn ($lines): bool => collect($lines)->pluck('key')->all() === ['orders']));
});

it('does not count another brand\'s records of a brand outside the viewer\'s reach', function (): void {
    [$admin, $brand] = userDetailsViewer(['platform.access-admin', 'identity.view-users', 'commerce.view-orders']);
    $user = userDetailsMember($brand);
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'ud-foreign-'.Str::lower(Str::random(4))]);
    Feature::for($foreign)->activate(app(ModuleGate::class)->featureName('commerce'));

    app(BrandContext::class)->set($foreign);
    Order::factory()->create(['payer_user_id' => $user->getKey()]);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('details.footprint', fn ($lines): bool => collect($lines)->firstWhere('key', 'orders')['count'] === 0));
});

it('still refuses an account outside the viewer\'s scope', function (): void {
    [$admin] = userDetailsViewer();
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'ud-out-'.Str::lower(Str::random(4))]);
    $stranger = userDetailsMember($foreign);

    $this->actingAs($admin)->get(USER_DETAILS_HOST.$stranger->getKey().'/edit')->assertNotFound();
});
