<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Konventix\Identity\Actions\CopySteamAvatar;
use Konventix\Identity\Actions\DeleteOwnAccount;
use Konventix\Identity\Actions\RemoveMembershipImage;
use Konventix\Identity\Actions\RemovePasskey;
use Konventix\Identity\Actions\RevokeOtherSessions;
use Konventix\Identity\Actions\RevokeSession;
use Konventix\Identity\Actions\SetAccountEmail;
use Konventix\Identity\Actions\SetMembershipImage;
use Konventix\Identity\Actions\UpdateOwnPassword;
use Konventix\Identity\Actions\UpdateOwnProfile;
use Konventix\Identity\Data\ProfileUpdateData;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\MyPasskeysQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;

/**
 * Step-5 R51/R52/R56: the person's own account settings write through
 * Actions that only the account holder (or a named system actor) may run,
 * Fortify's callbacks and the session reader live outside src/Actions and
 * src/Queries. Helper names are scoped to this file with `selfService`.
 */
function selfServiceProfileData(User $user, array $overrides = []): ProfileUpdateData
{
    return ProfileUpdateData::from([
        'name' => $user->name,
        'email' => $user->email,
        'username' => $user->username,
        'tagline' => null,
        'statusEmoji' => null,
        'socialLinks' => null,
        'visibility' => $user->profile_visibility->value,
        'timezone' => null,
        'listedInAttendees' => false,
        'locale' => null,
        ...$overrides,
    ]);
}

it('keeps Fortify callbacks and the session reader outside src/Actions and src/Queries', function (string $old, string $new): void {
    expect(class_exists($old))->toBeFalse("{$old} still exists")
        ->and(class_exists($new))->toBeTrue("{$new} is missing");
})->with([
    ['Konventix\Identity\Actions\CreateNewUser', 'Konventix\Identity\Fortify\CreateNewUser'],
    ['Konventix\Identity\Actions\ResetUserPassword', 'Konventix\Identity\Fortify\ResetUserPassword'],
    ['Konventix\Identity\Actions\AuthenticateUser', 'Konventix\Identity\Fortify\AuthenticateUser'],
    ['Konventix\Identity\Queries\ActiveSessionsQuery', 'Konventix\Identity\Sessions\ActiveSessions'],
    ['Konventix\Identity\Actions\UpdateMembershipImage', 'Konventix\Identity\Actions\SetMembershipImage'],
]);

it('updates the profile of the person signed in and announces it once', function (): void {
    Event::fake([UserProfileUpdated::class]);
    $user = User::factory()->create(['name' => 'Ada']);
    $this->actingAs($user);

    app(ActionDispatcher::class)->dispatch(UpdateOwnProfile::class, $user, selfServiceProfileData($user, ['name' => 'Ada L.']));

    expect($user->fresh()->name)->toBe('Ada L.');
    Event::assertDispatchedTimes(UserProfileUpdated::class, 1);
});

it('refuses every self-service write on somebody else\'s account', function (string $action, Closure $arguments): void {
    $victim = User::factory()->create();

    identityAssertDenied($action, ...$arguments($victim));
})->with([
    'profile' => [UpdateOwnProfile::class, fn (User $victim): array => [$victim, selfServiceProfileData($victim)]],
    'password' => [UpdateOwnPassword::class, fn (User $victim): array => [$victim, 'a-new-password-123']],
    'delete account' => [DeleteOwnAccount::class, fn (User $victim): array => [$victim]],
    'revoke a session' => [RevokeSession::class, fn (User $victim): array => [$victim, 'session-id']],
    'revoke other sessions' => [RevokeOtherSessions::class, fn (User $victim): array => [$victim, 'session-id']],
    'set the address' => [SetAccountEmail::class, fn (User $victim): array => [$victim, 'new@example.test']],
    'set an image' => [SetMembershipImage::class, fn (User $victim): array => [$victim, 'avatar', UploadedFile::fake()->image('a.png')]],
    'remove an image' => [RemoveMembershipImage::class, fn (User $victim): array => [$victim, 'avatar']],
    'copy the Steam avatar' => [CopySteamAvatar::class, fn (User $victim): array => [$victim]],
]);

it('refuses to remove a passkey of somebody else even when the account argument is the actor', function (): void {
    $owner = User::factory()->create();
    $passkey = Passkey::factory()->for($owner)->create();
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RemovePasskey::class, $stranger, $passkey))
        ->toThrow(AuthorizationDenied::class);
    expect(Passkey::query()->whereKey($passkey->getKey())->exists())->toBeTrue();
});

it('reads only the person\'s own passkeys', function (): void {
    $owner = User::factory()->create();
    $mine = Passkey::factory()->for($owner)->create();
    Passkey::factory()->for(User::factory())->create();
    $this->actingAs($owner);

    expect(app(ActionDispatcher::class)->query(MyPasskeysQuery::class)->pluck('id')->all())->toBe([$mine->getKey()]);
});

it('lets a named system actor run a self-service Action on any account', function (): void {
    $user = User::factory()->create(['name' => 'Before']);

    app(ActionDispatcher::class)->as(Actor::system('identity:test'))
        ->dispatch(UpdateOwnProfile::class, $user, selfServiceProfileData($user, ['name' => 'After']));

    expect($user->fresh()->name)->toBe('After');
});
