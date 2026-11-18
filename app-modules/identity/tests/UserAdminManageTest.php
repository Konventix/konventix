<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\Session;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #800 part 2: what the console can do to an account. Each operation is its
 * own Action with its own capability and audit entry; each is refused without
 * the capability, for an account outside the viewer's reach and where it would
 * do harm. Host `admin.console-admin.test` (`identityConsoleAdmin`); helpers
 * are prefixed `userManage*`.
 */
const USER_MANAGE_HOST = 'http://admin.console-admin.test/admin/users/';

const USER_MANAGE_ALL = [
    'platform.access-admin', 'identity.view-users',
    'identity.edit-user-profile', 'identity.resend-user-verification', 'identity.verify-user-email',
    'identity.send-user-password-reset', 'identity.reset-user-two-factor', 'identity.remove-user-passkey',
    'identity.unlink-user-social-account', 'identity.revoke-user-sessions',
];

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand}
 */
function userManageViewer(array $permissions = USER_MANAGE_ALL): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $brand = Brand::factory()->withDomain('um-'.Str::lower(Str::random(6)).'.test')->create(['operator_id' => $operator->getKey(), 'slug' => 'um-'.Str::lower(Str::random(6))]);

    return [$admin, $brand];
}

/** @param array<string, mixed> $attributes */
function userManageMember(Brand $brand, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return $user;
}

function userManageAudit(string $action, User $subject): ?AuditLogEntry
{
    return AuditLogEntry::query()->where('action', $action)->where('subject_id', $subject->getKey())->first();
}

/** @return int how many mails of the template the test has queued */
function userManageMails(string $template): int
{
    return Queue::pushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->templateKey === $template)->count();
}

function userManageToast(): ?string
{
    return (session(SessionKey::FLASH_DATA)['toast'] ?? [])['message'] ?? null;
}

it('refuses every operation without its capability and changes nothing', function (string $method, Closure $path): void {
    [$admin, $brand] = userManageViewer(['platform.access-admin', 'identity.view-users']);
    $user = userManageMember($brand, ['tagline' => 'before']);
    $user->forceFill(['email_verified_at' => null, 'two_factor_secret' => encrypt('s'), 'two_factor_confirmed_at' => now()])->save();
    $passkey = Passkey::factory()->for($user)->create();
    $identity = SocialIdentity::factory()->for($user)->create();

    $this->actingAs($admin)
        ->call($method, USER_MANAGE_HOST.$user->getKey().$path($passkey, $identity), ['visibility' => 'public'])
        ->assertForbidden();

    $user->refresh();
    expect($user->tagline)->toBe('before')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->passkeys()->count())->toBe(1)
        ->and($user->socialIdentities()->count())->toBe(1);
})->with([
    'profile fields' => ['PUT', fn () => '/profile-fields'],
    'resend verification' => ['POST', fn () => '/verification/resend'],
    'mark verified' => ['POST', fn () => '/verification'],
    'password reset' => ['POST', fn () => '/password-reset'],
    'two-factor reset' => ['DELETE', fn () => '/two-factor'],
    'passkey removal' => ['DELETE', fn (Passkey $key) => '/passkeys/'.$key->getKey()],
    'social unlink' => ['DELETE', fn (Passkey $key, SocialIdentity $identity) => '/social-accounts/'.$identity->getKey()],
    'end sessions' => ['DELETE', fn () => '/sessions'],
]);

it('treats an account outside the viewer\'s reach as not existing, for every operation', function (string $method, string $path): void {
    [$admin] = userManageViewer();
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'um-out-'.Str::lower(Str::random(4))]);
    $stranger = userManageMember($foreign);

    $this->actingAs($admin)->call($method, USER_MANAGE_HOST.$stranger->getKey().$path)->assertNotFound();
})->with([
    ['PUT', '/profile-fields?visibility=public'],
    ['POST', '/verification/resend'],
    ['POST', '/verification'],
    ['POST', '/password-reset'],
    ['DELETE', '/two-factor'],
    ['DELETE', '/sessions'],
]);

it('offers on the page only the operations the viewer holds the capability for', function (): void {
    [$admin, $brand] = userManageViewer(['platform.access-admin', 'identity.view-users', 'identity.reset-user-two-factor']);
    $user = userManageMember($brand);

    $this->actingAs($admin)->get(USER_MANAGE_HOST.$user->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('abilities.resetTwoFactor', true)
            ->where('abilities.editProfile', false)
            ->where('abilities.markVerified', false)
            ->where('abilities.sendPasswordReset', false)
            ->where('abilities.removePasskey', false)
            ->where('abilities.unlinkSocialAccount', false)
            ->where('abilities.revokeSessions', false));
});

it('saves the profile fields and preferences, announces them and audits which fields changed', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand, ['tagline' => 'old']);

    $this->actingAs($admin)->put(USER_MANAGE_HOST.$user->getKey().'/profile-fields', [
        'tagline' => 'Lag is a lifestyle',
        'statusEmoji' => '🎮',
        'socialLinks' => ['steam' => 'lagger', 'discord' => ''],
        'visibility' => 'event',
        'listedInAttendees' => true,
        'showSeatPublicly' => true,
        'emailNotifications' => false,
        'consoleShortcuts' => false,
    ])->assertRedirect(USER_MANAGE_HOST.$user->getKey().'/edit');

    $user->refresh();
    expect($user->tagline)->toBe('Lag is a lifestyle')
        ->and($user->status_emoji)->toBe('🎮')
        ->and($user->social_links)->toBe(['steam' => 'lagger'])
        ->and($user->profile_visibility->value)->toBe('event')
        ->and($user->listed_in_attendees)->toBeTrue()
        ->and($user->show_seat_publicly)->toBeTrue()
        ->and($user->preferences->emailNotifications)->toBeFalse()
        ->and($user->preferences->consoleShortcuts)->toBeFalse();

    $entry = userManageAudit('identity.account.profile-edited', $user);
    expect($entry)->not->toBeNull()
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and(json_encode($entry->context))->toContain('tagline')
        ->and(json_encode($entry->context))->not->toContain('Lag is a lifestyle');
});

it('refuses what the owner\'s own profile form would refuse', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand, ['tagline' => 'keep']);

    $this->actingAs($admin)->put(USER_MANAGE_HOST.$user->getKey().'/profile-fields', [
        'tagline' => str_repeat('x', 141),
        'statusEmoji' => 'ab',
        'socialLinks' => ['website' => 'not a url'],
        'visibility' => 'everybody',
    ])->assertSessionHasErrors(['tagline', 'statusEmoji', 'socialLinks.website', 'visibility']);

    expect($user->refresh()->tagline)->toBe('keep')
        ->and(AuditLogEntry::query()->where('action', 'identity.account.profile-edited')->exists())->toBeFalse();
});

it('records nothing when a save changes nothing', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);

    $this->actingAs($admin)->put(USER_MANAGE_HOST.$user->getKey().'/profile-fields', [
        'tagline' => null,
        'statusEmoji' => null,
        'socialLinks' => [],
        'visibility' => $user->profile_visibility->value,
        'listedInAttendees' => $user->listed_in_attendees,
        'showSeatPublicly' => $user->show_seat_publicly,
        'emailNotifications' => true,
        'consoleShortcuts' => true,
    ])->assertRedirect();

    expect(userManageAudit('identity.account.profile-edited', $user))->toBeNull();
});

it('resends the confirmation link and audits it', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill(['email_verified_at' => null])->save();
    Queue::fake();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/verification/resend')->assertRedirect();

    // An account that confirmed an address before gets the "changed address" wording (#648).
    expect(userManageMails('identity.verify-email-change'))->toBe(1)
        ->and(userManageAudit('identity.account.verification-resent', $user)?->actor_user_id)->toBe($admin->getKey());
});

it('does not resend to an address that is confirmed or cannot receive mail', function (): void {
    [$admin, $brand] = userManageViewer();
    Queue::fake();

    $confirmed = userManageMember($brand);
    $this->actingAs($admin)->post(USER_MANAGE_HOST.$confirmed->getKey().'/verification/resend')->assertSessionHasErrors('email');

    $undeliverable = userManageMember($brand);
    $undeliverable->forceFill(['email_verified_at' => null, 'email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'hard_bounce'])->save();
    $this->actingAs($admin)->post(USER_MANAGE_HOST.$undeliverable->getKey().'/verification/resend')->assertSessionHasErrors('email');

    expect(userManageMails('identity.verify-email') + userManageMails('identity.verify-email-change'))->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'identity.account.verification-resent')->exists())->toBeFalse();
});

it('marks the address verified once, audited, and says so when there was nothing to do', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/verification')->assertRedirect();
    expect($user->refresh()->email_verified_at)->not->toBeNull()
        ->and(userManageToast())->toBe(__('Address marked as verified.'));

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/verification')->assertRedirect();
    expect(AuditLogEntry::query()->where('action', 'identity.account.email-marked-verified')->where('subject_id', $user->getKey())->count())->toBe(1);
});

it('will not mark a stand-in or undeliverable address verified', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill(['email_verified_at' => null, 'email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'operator'])->save();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/verification')->assertRedirect();

    expect($user->refresh()->email_verified_at)->toBeNull()
        ->and(userManageAudit('identity.account.email-marked-verified', $user))->toBeNull();
});

it('holds the verified mark, two-factor reset and passkey removal to the reach rule of an address change', function (): void {
    [$admin, $brand] = userManageViewer();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->operator_id);
    PermissionModel::query()->firstOrCreate(['name' => 'platform.manage-api-tokens', 'guard_name' => 'web']);
    $stronger = userManageMember($brand);
    $stronger->forceFill(['email_verified_at' => null, 'two_factor_secret' => encrypt('s'), 'two_factor_confirmed_at' => now()])->save();
    $stronger->assignRole(Role::query()->create(['name' => 'Stronger', 'guard_name' => 'web', 'brand_id' => $brand->operator_id])->givePermissionTo('platform.manage-api-tokens'));
    $passkey = Passkey::factory()->for($stronger)->create();
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$stronger->getKey().'/verification')->assertForbidden();
    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$stronger->getKey().'/two-factor')->assertForbidden();
    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$stronger->getKey().'/passkeys/'.$passkey->getKey())->assertForbidden();

    expect($stronger->refresh()->email_verified_at)->toBeNull()
        ->and($stronger->two_factor_confirmed_at)->not->toBeNull()
        ->and($stronger->passkeys()->count())->toBe(1);
});

it('sends a password-reset link through the reset broker and audits it', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    Queue::fake();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/password-reset')->assertRedirect();

    expect(userManageMails('identity.password-reset'))->toBe(1)
        ->and(userManageAudit('identity.account.password-reset-sent', $user)?->actor_user_id)->toBe($admin->getKey())
        ->and(userManageToast())->toBe(__('Password reset link sent.'));
});

it('sends no reset link to an address that cannot receive mail', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill(['email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'hard_bounce'])->save();
    Queue::fake();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/password-reset')->assertSessionHasErrors('email');

    expect(userManageMails('identity.password-reset'))->toBe(0)
        ->and(userManageAudit('identity.account.password-reset-sent', $user))->toBeNull();
});

it('resets two-factor completely, audited once', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/two-factor')->assertRedirect();
    $user->refresh();

    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/two-factor')->assertRedirect();

    expect(AuditLogEntry::query()->where('action', 'identity.account.two-factor-reset')->where('subject_id', $user->getKey())->count())->toBe(1)
        ->and(userManageToast())->toBe(__('This account has no two-factor authentication to reset.'));
});

it('removes a passkey of the account, audited, and never one of another account', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $passkey = Passkey::factory()->for($user)->named('Phone')->create();
    $other = Passkey::factory()->named('Somebody else')->create();

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/passkeys/'.$other->getKey())->assertNotFound();
    expect(Passkey::query()->whereKey($other->getKey())->exists())->toBeTrue();

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/passkeys/'.$passkey->getKey())->assertRedirect();

    expect(Passkey::query()->whereKey($passkey->getKey())->exists())->toBeFalse()
        ->and(json_encode(userManageAudit('identity.account.passkey-removed', $user)?->context))->toContain('Phone');
});

it('unlinks a social account, audited, and keeps the last way in', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $steam = SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/social-accounts/'.$steam->getKey())->assertRedirect();

    expect(SocialIdentity::query()->whereKey($steam->getKey())->exists())->toBeFalse()
        ->and(json_encode(userManageAudit('identity.account.social-account-unlinked', $user)?->context))->toContain('steam');

    $steamOnly = userManageMember($brand);
    $steamOnly->forceFill(['password' => null])->save();
    $only = SocialIdentity::factory()->for($steamOnly)->create(['provider' => 'steam']);

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$steamOnly->getKey().'/social-accounts/'.$only->getKey())->assertSessionHasErrors('provider');

    expect(SocialIdentity::query()->whereKey($only->getKey())->exists())->toBeTrue()
        ->and(userManageAudit('identity.account.social-account-unlinked', $steamOnly))->toBeNull();
});

it('leaves the console single sign-on identity and another account\'s identity alone', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $oidc = SocialIdentity::factory()->for($user)->create(['provider' => 'oidc', 'provider_user_id' => 'https://idp.test/|s']);
    $foreign = SocialIdentity::factory()->create(['provider' => 'steam']);

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/social-accounts/'.$oidc->getKey())->assertForbidden();
    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/social-accounts/'.$foreign->getKey())->assertNotFound();

    expect(SocialIdentity::query()->whereKey($oidc->getKey())->exists())->toBeTrue()
        ->and(SocialIdentity::query()->whereKey($foreign->getKey())->exists())->toBeTrue();
});

it('ends every session of the account and audits how many', function (): void {
    config()->set('session.driver', 'database');
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $bystander = userManageMember($brand);

    foreach (['one', 'two'] as $id) {
        Session::query()->create(['id' => 'manage-'.$id, 'user_id' => $user->getKey(), 'ip_address' => '10.0.0.1', 'user_agent' => 'X', 'payload' => base64_encode(serialize([])), 'last_activity' => now()->timestamp]);
    }
    Session::query()->create(['id' => 'manage-other', 'user_id' => $bystander->getKey(), 'ip_address' => '10.0.0.2', 'user_agent' => 'X', 'payload' => base64_encode(serialize([])), 'last_activity' => now()->timestamp]);

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/sessions')->assertRedirect();

    expect(Session::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(Session::query()->where('user_id', $bystander->getKey())->count())->toBe(1)
        ->and(json_encode(userManageAudit('identity.account.sessions-revoked', $user)?->context))->toContain('2');
});

it('ends nothing and records nothing where the installation stores no listable sessions', function (): void {
    config()->set('session.driver', 'array');
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);

    $this->actingAs($admin)->delete(USER_MANAGE_HOST.$user->getKey().'/sessions')->assertRedirect();

    expect(userManageAudit('identity.account.sessions-revoked', $user))->toBeNull();
});

it('refuses the operations on a merged account', function (): void {
    [$admin, $brand] = userManageViewer();
    $user = userManageMember($brand);
    $user->forceFill(['state' => AccountState::Merged])->save();

    $this->actingAs($admin)->post(USER_MANAGE_HOST.$user->getKey().'/password-reset')->assertForbidden();
    $this->actingAs($admin)->put(USER_MANAGE_HOST.$user->getKey().'/profile-fields', ['visibility' => 'public'])->assertForbidden();
});
