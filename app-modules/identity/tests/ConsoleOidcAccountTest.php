<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyForgetFailed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\SignInWithConsoleOidc;
use Konventix\Identity\Actions\SyncConsoleOidcRoles;
use Konventix\Identity\ConsoleSso\ConsoleOidcOutcome;
use Konventix\Identity\ConsoleSso\ConsoleOidcSignInResult;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\ConsoleOidcIdentityLinked;
use Konventix\Identity\Events\ConsoleRoleGrantedByOidc;
use Konventix\Identity\Events\ConsoleRoleRevokedByOidc;
use Konventix\Identity\Events\SocialIdentityAnnounced;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\UserCreatedByOidc;
use Konventix\Identity\Models\ConsoleOidcRoleGrant;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\MaterializeOperatorAdminRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * #534 spec §4–§5 and §9 "Matching", "Creation", "Sync": the account and
 * role decisions of a console OIDC sign-in, dispatched the way the callback
 * dispatches them. Host `admin.oidcacct.test`; `oidcAccount*` helpers are
 * scoped to this file.
 */
beforeEach(function (): void {
    $this->operator = identityOidcOperator('admin.oidcacct.test');
    $this->adminRole = identityOidcRole((string) $this->operator->getKey(), 'OIDC Account Admin');
    identityOidcMap('konventix-admins', $this->adminRole);
});

/**
 * @param  array<string, mixed>  $overrides  constructor arguments of OidcIdentity
 */
function oidcAccountIdentity(array $overrides = []): OidcIdentity
{
    return new OidcIdentity(...array_merge([
        'issuer' => 'https://idp.test/',
        'subject' => 'subject-1',
        'email' => 'staff@example.test',
        'emailVerified' => true,
        'name' => 'Staff Member',
        'preferredUsername' => 'staff',
        'groups' => ['konventix-admins'],
    ], $overrides));
}

function oidcAccountSignIn(OidcIdentity $identity): ConsoleOidcSignInResult
{
    return app(ActionDispatcher::class)
        ->as(Actor::system(SignInWithConsoleOidc::ACTOR))
        ->dispatch(SignInWithConsoleOidc::class, $identity);
}

function oidcAccountLink(User $user, string $subject = 'subject-1'): void
{
    SocialIdentity::factory()->for($user)->create([
        'provider' => OidcIdentity::PROVIDER,
        'provider_user_id' => 'https://idp.test/|'.$subject,
    ]);
}

it('creates the account with the mapped role when nobody matches', function (): void {
    Event::fake([UserCreatedByOidc::class, ConsoleRoleGrantedByOidc::class, SocialIdentityLinked::class]);

    $result = oidcAccountSignIn(oidcAccountIdentity());
    $user = $result->user;

    expect($result->outcome)->toBe(ConsoleOidcOutcome::SignedIn)
        ->and($user)->toBeInstanceOf(User::class)
        ->and($user->name)->toBe('Staff Member')
        ->and($user->email)->toBe('staff@example.test')
        ->and($user->hasPassword())->toBeFalse()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->state)->toBe(AccountState::Active)
        ->and(SocialIdentity::query()->where('user_id', $user->getKey())->where('provider', 'oidc')->value('provider_user_id'))->toBe('https://idp.test/|subject-1')
        ->and(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()])
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $user->getKey())->pluck('role_id')->all())->toBe([(string) $this->adminRole->getKey()]);

    Event::assertDispatched(UserCreatedByOidc::class, fn (UserCreatedByOidc $event): bool => $event->userId === $user->getKey() && $event->emailVerified);
    Event::assertDispatched(ConsoleRoleGrantedByOidc::class, fn (ConsoleRoleGrantedByOidc $event): bool => $event->roleId === (string) $this->adminRole->getKey() && $event->brandId === null);
    Event::assertNotDispatched(SocialIdentityLinked::class);
});

it('leaves the address unconfirmed when the provider does not vouch for it', function (): void {
    $user = oidcAccountSignIn(oidcAccountIdentity(['emailVerified' => false, 'email' => 'new@example.test']))->user;

    expect($user?->email_verified_at)->toBeNull();
});

it('creates nothing when the groups map to no role', function (): void {
    $result = oidcAccountSignIn(oidcAccountIdentity(['groups' => ['visitors']]));

    expect($result->outcome)->toBe(ConsoleOidcOutcome::NoRole)
        ->and($result->user)->toBeNull()
        ->and(User::query()->where('email', 'staff@example.test')->exists())->toBeFalse()
        ->and($result->outcome->message())->toBe(__('No console access is set up for your account.'));
});

it('matches group names exactly', function (): void {
    expect(oidcAccountSignIn(oidcAccountIdentity(['groups' => ['Konventix-Admins']]))->outcome)
        ->toBe(ConsoleOidcOutcome::NoRole);
});

it('finds the account by its subject, whatever address the token carries now', function (): void {
    $user = User::factory()->create(['email' => 'old@example.test']);
    oidcAccountLink($user);

    $result = oidcAccountSignIn(oidcAccountIdentity(['email' => 'new@example.test']));

    expect($result->user?->getKey())->toBe($user->getKey())
        ->and(User::query()->count())->toBe(1);
});

it('links an existing account by its confirmed address, whatever the case', function (): void {
    Event::fake([ConsoleOidcIdentityLinked::class]);
    $user = User::factory()->create(['email' => 'staff@example.test']);

    $result = oidcAccountSignIn(oidcAccountIdentity(['email' => 'Staff@Example.TEST']));

    expect($result->user?->getKey())->toBe($user->getKey())
        ->and(SocialIdentity::query()->where('user_id', $user->getKey())->where('provider', 'oidc')->exists())->toBeTrue();
    Event::assertDispatched(ConsoleOidcIdentityLinked::class, fn (ConsoleOidcIdentityLinked $event): bool => $event->userId === $user->getKey());
});

it('never matches an existing account by an unconfirmed address', function (): void {
    $user = User::factory()->create(['email' => 'staff@example.test']);

    $result = oidcAccountSignIn(oidcAccountIdentity(['emailVerified' => false]));

    expect($result->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and(SocialIdentity::query()->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(1);
});

it('refuses to create an account without an address', function (): void {
    expect(oidcAccountSignIn(oidcAccountIdentity(['email' => null]))->outcome)
        ->toBe(ConsoleOidcOutcome::AddressConflict);
});

it('never re-points an account that holds another subject', function (): void {
    $user = User::factory()->create(['email' => 'staff@example.test']);
    oidcAccountLink($user, 'subject-other');

    expect(oidcAccountSignIn(oidcAccountIdentity())->outcome)->toBe(ConsoleOidcOutcome::AddressConflict);
});

it('refuses locked, anonymised and merged accounts without touching their roles', function (AccountState $state, ConsoleOidcOutcome $outcome): void {
    $user = User::factory()->create(['state' => $state]);
    oidcAccountLink($user);

    $result = oidcAccountSignIn(oidcAccountIdentity());

    expect($result->outcome)->toBe($outcome)
        ->and($result->user)->toBeNull()
        ->and(identityOidcRolesOf($user))->toBe([]);
})->with([
    'locked' => [AccountState::Locked, ConsoleOidcOutcome::AccountLocked],
    'anonymised' => [AccountState::Anonymized, ConsoleOidcOutcome::AccountClosed],
    'merged' => [AccountState::Merged, ConsoleOidcOutcome::AccountClosed],
]);

it('revokes a role it granted once the group is gone, and drops the record', function (): void {
    Event::fake([ConsoleRoleRevokedByOidc::class]);
    $user = oidcAccountSignIn(oidcAccountIdentity())->user;

    $result = oidcAccountSignIn(oidcAccountIdentity(['groups' => []]));

    expect($result->outcome)->toBe(ConsoleOidcOutcome::SignedIn)
        ->and(identityOidcRolesOf($user))->toBe([])
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $user->getKey())->exists())->toBeFalse();
    Event::assertDispatched(ConsoleRoleRevokedByOidc::class);
});

it('never records or revokes a role somebody assigned by hand', function (): void {
    $user = User::factory()->create(['email' => 'staff@example.test']);
    oidcAccountLink($user);
    app(AssignRoleToUser::class)->handle($this->adminRole, (string) $user->getKey());

    oidcAccountSignIn(oidcAccountIdentity());
    expect(ConsoleOidcRoleGrant::query()->where('user_id', $user->getKey())->exists())->toBeFalse();

    oidcAccountSignIn(oidcAccountIdentity(['groups' => []]));
    expect(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()]);
});

it('grants a brand-scoped role on its brand', function (): void {
    $brand = Brand::factory()->for($this->operator)->create();
    $crew = identityOidcRole((string) $brand->getKey(), 'OIDC Brand Crew');
    identityOidcMap('crew', $crew, (string) $brand->getKey());

    $user = oidcAccountSignIn(oidcAccountIdentity(['groups' => ['crew']]))->user;

    expect(DB::table('model_has_roles')->where('model_id', $user->getKey())->where('role_id', $crew->getKey())->value('brand_id'))->toBe((string) $brand->getKey())
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $user->getKey())->value('brand_id'))->toBe((string) $brand->getKey());
});

it('ignores a mapping whose role has been deleted', function (): void {
    $ghost = identityOidcRole((string) $this->operator->getKey(), 'OIDC Ghost');
    identityOidcMap('ghosts', $ghost);
    $ghost->delete();

    $user = oidcAccountSignIn(oidcAccountIdentity(['groups' => ['ghosts', 'konventix-admins']]))->user;

    expect(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()]);
});

it('records creation, grants and revocations as the sign-in system actor', function (): void {
    $user = oidcAccountSignIn(oidcAccountIdentity())->user;
    oidcAccountSignIn(oidcAccountIdentity(['groups' => []]));

    $created = AuditLogEntry::query()->where('action', 'identity.console-oidc.user-created')->sole();
    $granted = AuditLogEntry::query()->where('action', 'identity.console-oidc.role-granted')->sole();
    $revoked = AuditLogEntry::query()->where('action', 'identity.console-oidc.role-revoked')->sole();

    expect($created->subject_id)->toBe($user->getKey())
        ->and($granted->actor_type)->toBe('system')
        ->and($granted->actor_id)->toBe('identity:console-oidc')
        ->and($granted->context)->toMatchArray(['role_id' => (string) $this->adminRole->getKey()])
        ->and($revoked->subject_id)->toBe($user->getKey());
});

it('cannot be run by a person', function (): void {
    $this->actingAs(User::factory()->create());

    app(ActionDispatcher::class)->dispatch(SignInWithConsoleOidc::class, oidcAccountIdentity());
})->throws(AuthorizationDenied::class);

it('neither lists nor unlinks the console identity on a brand host', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    oidcAccountLink($user);

    $this->actingAs($user)->get(route('linked-accounts.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('accounts', fn ($accounts): bool => ! collect($accounts)->pluck('provider')->contains('oidc')));

    $this->actingAs($user)->delete(route('linked-accounts.destroy', ['provider' => 'oidc']))->assertRedirect();

    expect(SocialIdentity::query()->where('user_id', $user->getKey())->where('provider', 'oidc')->exists())->toBeTrue();
});

it('does not count the console identity as a way into a brand account', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['password' => null]);
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);
    oidcAccountLink($user);

    $this->actingAs($user)->delete(route('linked-accounts.destroy', ['provider' => 'steam']))
        ->assertSessionHasErrors('provider');

    expect(SocialIdentity::query()->where('user_id', $user->getKey())->where('provider', 'steam')->exists())->toBeTrue();
});

it('does not announce the console identity to other modules', function (): void {
    Event::fake([SocialIdentityAnnounced::class]);
    $user = User::factory()->create();
    SocialIdentity::factory()->for($user)->create(['provider' => 'steam']);
    oidcAccountLink($user);

    $this->artisan('identity:announce-social-identities')->assertSuccessful();

    Event::assertDispatchedTimes(SocialIdentityAnnounced::class, 1);
    Event::assertDispatched(SocialIdentityAnnounced::class, fn (SocialIdentityAnnounced $event): bool => $event->provider === 'steam');
});

it('truncates a name claim to 255 characters', function (): void {
    $identity = OidcIdentity::ofClaims([
        'iss' => 'https://idp.test/',
        'sub' => 'subject-long',
        'email' => 'long-name@example.test',
        'email_verified' => true,
        'name' => str_repeat('ä', 300),
        'groups' => ['konventix-admins'],
    ], 'groups');

    $user = oidcAccountSignIn($identity)->user;

    expect($user)->toBeInstanceOf(User::class)
        ->and(mb_strlen((string) $user->name))->toBe(255);
});

it('treats an address longer than 255 characters as absent', function (): void {
    $address = str_repeat('a', 250).'@example.test';

    $identity = OidcIdentity::ofClaims([
        'iss' => 'https://idp.test/',
        'sub' => 'subject-long',
        'email' => $address,
        'email_verified' => true,
        'name' => 'Long Address',
        'groups' => ['konventix-admins'],
    ], 'groups');

    expect($identity->email)->toBeNull();

    $result = oidcAccountSignIn($identity);

    expect($result->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and(User::query()->count())->toBe(0);
});

it('never matches an existing account by an address longer than 255 characters', function (): void {
    $user = User::factory()->create(['email' => 'staff@example.test']);

    $identity = OidcIdentity::ofClaims([
        'iss' => 'https://idp.test/',
        'sub' => 'subject-long',
        'email' => str_repeat('a', 250).'@example.test',
        'email_verified' => true,
        'groups' => ['konventix-admins'],
    ], 'groups');

    expect(oidcAccountSignIn($identity)->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and(SocialIdentity::query()->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('never links a local account whose own address is unconfirmed, and creates nothing', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'staff@example.test']);

    $result = oidcAccountSignIn(oidcAccountIdentity());

    expect($result->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and($result->user)->toBeNull()
        ->and(SocialIdentity::query()->where('provider', 'oidc')->exists())->toBeFalse()
        ->and(identityOidcRolesOf($user))->toBe([])
        ->and(User::query()->count())->toBe(1);
});

it('links a local account whose own address is confirmed', function (): void {
    $user = User::factory()->create(['email' => 'staff@example.test', 'email_verified_at' => now()]);

    $result = oidcAccountSignIn(oidcAccountIdentity());

    expect($result->user?->getKey())->toBe($user->getKey())
        ->and(SocialIdentity::query()->where('user_id', $user->getKey())->where('provider', 'oidc')->exists())->toBeTrue()
        ->and(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()]);
});

it('refuses an address that matches more than one account', function (): void {
    // Postgres' unique index is case-sensitive: two rows can differ in case alone.
    User::factory()->create(['email' => 'staff@example.test']);
    User::factory()->create(['email' => 'Staff@example.test']);

    $result = oidcAccountSignIn(oidcAccountIdentity());

    expect($result->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and(SocialIdentity::query()->where('provider', 'oidc')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(2);
});

it('drops the cached permissions after the sign-in transaction has committed', function (): void {
    $levels = [];
    $cacheKey = app(PermissionRegistrar::class)->cacheKey;
    // The array store reports a forget of an absent key as a failed one.
    Event::listen([KeyForgotten::class, KeyForgetFailed::class], function (KeyForgotten|KeyForgetFailed $event) use (&$levels, $cacheKey): void {
        if ($event->key === $cacheKey) {
            $levels[] = DB::transactionLevel();
        }
    });
    $outside = DB::transactionLevel();

    oidcAccountSignIn(oidcAccountIdentity());

    expect($levels)->not->toBeEmpty()
        ->and(end($levels))->toBe($outside);
});

it('lets the account use the granted role on a fresh permission read', function (): void {
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();

    $user = oidcAccountSignIn(oidcAccountIdentity())->user;

    $registrar->forgetCachedPermissions();
    $registrar->setPermissionsTeamId((string) $this->operator->getKey());

    expect(User::query()->findOrFail($user->getKey())->can('platform.access-admin'))->toBeTrue();
});

it('cannot sync roles when run by a person', function (): void {
    $this->actingAs(User::factory()->create());

    app(ActionDispatcher::class)->dispatch(SyncConsoleOidcRoles::class, User::factory()->create(), new Collection);
})->throws(AuthorizationDenied::class);

it('keeps the role OIDC owns under OIDC after the account is merged into another', function (): void {
    $closed = oidcAccountSignIn(oidcAccountIdentity())->user;
    $survivor = User::factory()->create(['email' => 'survivor@example.test']);
    oidcAccountLink($survivor, 'subject-2');

    identityMergeDispatch((string) $survivor->getKey(), (string) $closed->getKey());

    expect(ConsoleOidcRoleGrant::query()->where('user_id', $closed->getKey())->exists())->toBeFalse()
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $survivor->getKey())->pluck('role_id')->all())->toBe([(string) $this->adminRole->getKey()])
        ->and(identityOidcRolesOf($survivor))->toBe([(string) $this->adminRole->getKey()]);

    // The group is gone: the survivor's next sign-in takes the moved role away.
    oidcAccountSignIn(oidcAccountIdentity(['subject' => 'subject-2', 'email' => 'survivor@example.test', 'groups' => []]));

    expect(identityOidcRolesOf($survivor))->toBe([])
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $survivor->getKey())->exists())->toBeFalse();
});

it('drops a moved grant the survivor already holds, leaving one record', function (): void {
    $closed = oidcAccountSignIn(oidcAccountIdentity())->user;
    $survivor = oidcAccountSignIn(oidcAccountIdentity(['subject' => 'subject-2', 'email' => 'survivor@example.test']))->user;

    identityMergeDispatch((string) $survivor->getKey(), (string) $closed->getKey());

    expect(ConsoleOidcRoleGrant::query()->where('role_id', $this->adminRole->getKey())->pluck('user_id')->all())->toBe([(string) $survivor->getKey()])
        ->and(identityOidcRolesOf($survivor))->toBe([(string) $this->adminRole->getKey()]);
});

it('keeps a role the survivor was given by hand as hand-assigned after a merge', function (): void {
    $closed = oidcAccountSignIn(oidcAccountIdentity())->user;
    $survivor = User::factory()->create(['email' => 'survivor@example.test']);
    oidcAccountLink($survivor, 'subject-2');
    app(AssignRoleToUser::class)->handle($this->adminRole, (string) $survivor->getKey());

    identityMergeDispatch((string) $survivor->getKey(), (string) $closed->getKey());

    expect(ConsoleOidcRoleGrant::query()->where('role_id', $this->adminRole->getKey())->exists())->toBeFalse();

    oidcAccountSignIn(oidcAccountIdentity(['subject' => 'subject-2', 'email' => 'survivor@example.test', 'groups' => []]));

    expect(identityOidcRolesOf($survivor))->toBe([(string) $this->adminRole->getKey()]);
});

it('answers a reset-link request for an unvouched single sign-on account without a token, inside the broker timebox', function (): void {
    Queue::fake();
    config(['auth.timebox_duration' => 123456]);

    $spy = new class extends Timebox
    {
        /** @var list<int> */
        public array $durations = [];

        public function call(callable $callback, int $microseconds)
        {
            $this->durations[] = $microseconds;

            return $callback($this);
        }
    };
    app()->instance(Timebox::class, $spy);

    $unvouched = oidcAccountSignIn(oidcAccountIdentity(['emailVerified' => false]))->user;
    expect($unvouched->email_verified_at)->toBeNull();

    $this->from('http://admin.oidcacct.test/forgot-password')
        ->post('http://admin.oidcacct.test/forgot-password', ['email' => 'staff@example.test'])
        ->assertSessionHas('status');

    expect(DB::table('password_reset_tokens')->where('email', 'staff@example.test')->exists())->toBeFalse()
        ->and($spy->durations)->toBe([123456]);
});

it('still sends a reset link to a single sign-on account whose address is confirmed, and to a local account', function (): void {
    Queue::fake();

    oidcAccountSignIn(oidcAccountIdentity());
    User::factory()->create(['email' => 'local@example.test', 'email_verified_at' => null]);

    $this->post('http://admin.oidcacct.test/forgot-password', ['email' => 'staff@example.test'])->assertSessionHas('status');
    $this->post('http://admin.oidcacct.test/forgot-password', ['email' => 'local@example.test'])->assertSessionHas('status');

    expect(DB::table('password_reset_tokens')->where('email', 'staff@example.test')->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', 'local@example.test')->exists())->toBeTrue();
});

it('refuses a password reset submitted for an unvouched single sign-on account', function (): void {
    $unvouched = oidcAccountSignIn(oidcAccountIdentity(['emailVerified' => false]))->user;
    $token = Password::broker()->createToken($unvouched);

    $this->from('http://admin.oidcacct.test/login')
        ->post('http://admin.oidcacct.test/reset-password', [
            'token' => $token,
            'email' => 'staff@example.test',
            'password' => 'Correct-Horse-9-Battery',
            'password_confirmation' => 'Correct-Horse-9-Battery',
        ])
        ->assertSessionHasErrors('email');

    expect($unvouched->fresh()?->password)->toBeNull();
});

it('answers a sign-in that loses the race for the address with a refusal, not a 500', function (): void {
    // The address is free at the check and taken a moment later: the row
    // another request commits in between makes the insert collide.
    User::creating(function (User $user): void {
        DB::table('users')->insert([
            'id' => (string) Str::ulid(),
            'name' => 'Racer',
            'email' => $user->email,
            'username' => 'racer-'.Str::lower(Str::random(6)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $result = oidcAccountSignIn(oidcAccountIdentity());

    expect($result->outcome)->toBe(ConsoleOidcOutcome::AddressConflict)
        ->and(SocialIdentity::query()->where('provider', 'oidc')->exists())->toBeFalse();
});

it('refuses the sign-in of the last operator admin whose group is gone, unless keep_last_admin is on (#753)', function (): void {
    $this->adminRole->forceFill(['default_key' => MaterializeOperatorAdminRole::DEFAULT_KEY])->save();
    $user = oidcAccountSignIn(oidcAccountIdentity())->user;

    // Off, as before: the dispatcher's system actor puts the last-holder rule of
    // `RevokeRoleFromUser` in force, so the revoke throws and the role stays.
    expect(fn () => oidcAccountSignIn(oidcAccountIdentity(['groups' => []])))->toThrow(ValidationException::class);
    expect(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()]);

    // On: the sign-in goes through, the role and its record stay.
    config(['identity.console_oidc.keep_last_admin' => true]);
    expect(oidcAccountSignIn(oidcAccountIdentity(['groups' => []]))->outcome)->toBe(ConsoleOidcOutcome::SignedIn)
        ->and(identityOidcRolesOf($user))->toBe([(string) $this->adminRole->getKey()])
        ->and(ConsoleOidcRoleGrant::query()->where('user_id', $user->getKey())->exists())->toBeTrue();
});

it('still revokes the operator admin role under keep_last_admin when somebody else holds it (#753)', function (): void {
    config(['identity.console_oidc.keep_last_admin' => true]);
    $this->adminRole->forceFill(['default_key' => MaterializeOperatorAdminRole::DEFAULT_KEY])->save();
    $user = oidcAccountSignIn(oidcAccountIdentity())->user;
    app(AssignRoleToUser::class)->handle($this->adminRole, (string) User::factory()->create()->getKey());

    oidcAccountSignIn(oidcAccountIdentity(['groups' => []]));

    expect(identityOidcRolesOf($user))->toBe([]);
});
