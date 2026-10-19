<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\ClearEmailUndeliverable;
use Konventix\Identity\Actions\MarkEmailUndeliverable;
use Konventix\Identity\Actions\SetAccountEmail;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Events\UserEmailMarkedUndeliverable;
use Konventix\Identity\Events\UserEmailUndeliverableCleared;
use Konventix\Identity\Gdpr\IdentityGdprHandler;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * #529: the state "this account's address no longer arrives" - the columns,
 * the model questions, the one hook that ends it, the two Actions that write
 * it, their contract events and audit rows, the in-app notice and GDPR.
 * `undeliverable*` helper names are scoped to this file (.ai/rules/tests.md).
 */
function undeliverableDispatch(string $action, mixed ...$arguments): mixed
{
    return app(ActionDispatcher::class)->as(Actor::system('undeliverable-test'))->dispatch($action, ...$arguments);
}

function undeliverableNotices(User $user): int
{
    return InboxNotification::withoutBrandScope()
        ->where('recipient_id', $user->getKey())
        ->where('topic_key', 'identity.email-undeliverable')
        ->count();
}

/**
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function undeliverableConsoleAdmin(array $permissions = ['platform.access-admin', 'identity.manage-users']): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.undeliverable.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Undeliverable Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

// --- the model -------------------------------------------------------------

it('builds a marked account with the factory state', function (): void {
    $user = User::factory()->undeliverable()->create();

    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('hard_bounce')
        ->and($user->email_verified_at)->toBeNull();

    $operator = User::factory()->undeliverable('operator')->create();
    expect($operator->email_undeliverable_reason)->toBe('operator');

    expect(User::factory()->create()->isEmailUndeliverable())->toBeFalse();
});

it('answers false to hasVerifiedEmail while the address is marked, even when it was verified', function (): void {
    $marked = User::factory()->undeliverable()->create(['email_verified_at' => now()]);

    expect($marked->email_verified_at)->not->toBeNull()
        ->and($marked->hasVerifiedEmail())->toBeFalse()
        ->and(User::factory()->create()->hasVerifiedEmail())->toBeTrue()
        ->and(User::factory()->unverified()->create()->hasVerifiedEmail())->toBeFalse();
});

it('asks for a new address from a placeholder account, a marked one, or both', function (): void {
    $placeholder = User::factory()->unverified()->create(['email' => PlaceholderEmail::forSteam('76561198000000529')]);
    $marked = User::factory()->undeliverable()->create();
    $both = User::factory()->undeliverable()->create(['email' => PlaceholderEmail::forSteam('76561198000000530')]);

    expect($placeholder->mustChangeEmail())->toBeTrue()
        ->and($marked->mustChangeEmail())->toBeTrue()
        ->and($both->mustChangeEmail())->toBeTrue()
        ->and(User::factory()->create()->mustChangeEmail())->toBeFalse();
});

it('sends no verification mail to a marked address, and one to an unmarked one', function (): void {
    $this->withBrand();
    Queue::fake();

    User::factory()->undeliverable()->create()->sendEmailVerificationNotification();
    Queue::assertNotPushed(SendQueuedMessage::class);

    $user = User::factory()->unverified()->create();
    $user->sendEmailVerificationNotification();

    $pushed = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email',
    );
    expect($pushed)->toHaveCount(1);
});

it('does not end the state when an old verification link is followed, and sends no welcome mail', function (): void {
    $this->withBrand();
    Queue::fake();
    $user = User::factory()->undeliverable()->create(['email' => 'dead@example.test']);

    $this->actingAs($user)->get(URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->getKey(), 'hash' => sha1('dead@example.test')],
    ));

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    // Fortify still fires `Verified`; `SendWelcomeOnVerified` must not mail
    // the dead address (U3), whatever the mark's reason.
    Queue::assertNotPushed(SendQueuedMessage::class);
});

// --- the one hook ----------------------------------------------------------

it('clears the mark when the profile form changes the address', function (): void {
    $this->withBrand();
    $user = User::factory()->undeliverable()->create(['email' => 'old@example.test']);

    $this->actingAs($user)->patch('/settings/profile', [
        'name' => $user->name,
        'email' => 'new@example.test',
        'username' => 'ada-lovelace',
        'tagline' => 'First programmer',
        'statusEmoji' => '🚀',
        'socialLinks' => ['x' => 'ada', 'website' => 'https://example.test'],
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ])->assertRedirect();

    $user->refresh();
    expect($user->email)->toBe('new@example.test')
        ->and($user->email_undeliverable_at)->toBeNull()
        ->and($user->email_undeliverable_reason)->toBeNull();
});

it('clears the mark in SetAccountEmail', function (): void {
    $this->withBrand();
    Queue::fake();
    $user = User::factory()->undeliverable()->create(['email' => 'old@example.test']);

    app(SetAccountEmail::class)->handle($user, 'new@example.test');

    $user->refresh();
    expect($user->email)->toBe('new@example.test')
        ->and($user->isEmailUndeliverable())->toBeFalse()
        ->and($user->email_undeliverable_reason)->toBeNull();
});

it('clears the mark in UpdateUserAccount', function (): void {
    $this->withBrand();
    Queue::fake();
    $user = User::factory()->undeliverable('operator')->create(['email' => 'old@example.test']);

    app(UpdateUserAccount::class)->handle($user, new AdminUpdateUserData(
        name: $user->name,
        email: 'new@example.test',
        locale: null,
        timezone: null,
    ));

    $user->refresh();
    expect($user->email)->toBe('new@example.test')
        ->and($user->isEmailUndeliverable())->toBeFalse();
});

it('keeps the mark when the save does not touch the address, or only changes its case', function (): void {
    $user = User::factory()->undeliverable()->create(['email' => 'Dead@Example.test']);

    $user->forceFill(['name' => 'Renamed'])->save();
    expect($user->fresh()->isEmailUndeliverable())->toBeTrue();

    $user->forceFill(['email' => 'dead@example.test'])->save();
    expect($user->fresh()->isEmailUndeliverable())->toBeTrue();

    $user->forceFill(['email' => 'alive@example.test'])->save();
    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

it('lets a save that sets the mark and the address together keep the mark', function (): void {
    $user = User::factory()->create(['email' => 'old@example.test']);

    $user->forceFill([
        'email' => 'new@example.test',
        'email_undeliverable_at' => now(),
        'email_undeliverable_reason' => 'operator',
    ])->save();

    expect($user->fresh()->isEmailUndeliverable())->toBeTrue();
});

// --- MarkEmailUndeliverable ------------------------------------------------

it('marks an account, clears the verification and leaves exactly one in-app notice', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(), (string) $brand->getKey());

    expect(undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'hard_bounce'))->toBeTrue();

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('hard_bounce')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    $notices = InboxNotification::withoutBrandScope()->where('recipient_id', $user->getKey())->get();
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->topic_key)->toBe('identity.email-undeliverable')
        ->and($notices->first()->url)->toContain('/email/verify');
});

it('changes nothing and sends nothing when the account is already marked', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(), (string) $brand->getKey());
    Event::fake([UserEmailMarkedUndeliverable::class]);

    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'hard_bounce');

    expect(undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'operator', 'second'))->toBeFalse();

    $user->refresh();
    expect($user->email_undeliverable_reason)->toBe('hard_bounce')
        ->and(undeliverableNotices($user))->toBe(1);
    Event::assertDispatchedTimes(UserEmailMarkedUndeliverable::class, 1);
});

it('sends a fresh notice for a fresh transition: mark, clear, mark again', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(), (string) $brand->getKey());

    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'hard_bounce');
    expect(undeliverableDispatch(ClearEmailUndeliverable::class, $user))->toBeTrue();
    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'operator', 'Phoned');

    expect(undeliverableNotices($user))->toBe(2)
        ->and($user->refresh()->email_undeliverable_reason)->toBe('operator');
});

it('refuses a reason that is not a known code before writing anything', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    expect(fn () => undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'because'))->toThrow(ValueError::class);
    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

it('emits the contract event with the reason, the time, the note and no actor for a system mark', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(), (string) $brand->getKey());
    Event::fake([UserEmailMarkedUndeliverable::class]);

    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'operator', 'Phoned the person');

    Event::assertDispatched(UserEmailMarkedUndeliverable::class, fn (UserEmailMarkedUndeliverable $event): bool => $event->userId === $user->getKey()
        && $event->reasonCode === 'operator'
        && $event->note === 'Phoned the person'
        && $event->actorUserId === null
        && $event->markedAt === $user->fresh()->email_undeliverable_at->toIso8601String());
});

it('writes one audit row per mark and per clear, with the system actor named', function (): void {
    $brand = $this->withBrand();
    $user = identityProjectRecipient(User::factory()->create(), (string) $brand->getKey());

    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'hard_bounce');
    undeliverableDispatch(MarkEmailUndeliverable::class, $user, 'hard_bounce');
    undeliverableDispatch(ClearEmailUndeliverable::class, $user);
    undeliverableDispatch(ClearEmailUndeliverable::class, $user);

    $marked = AuditLogEntry::query()->where('action', 'identity.email.marked-undeliverable')->sole();
    expect($marked->subject_id)->toBe($user->getKey())
        ->and($marked->actor_type)->toBe('system')
        ->and($marked->actor_id)->toBe('undeliverable-test')
        ->and($marked->context)->toBe(['reason_code' => 'hard_bounce']);

    $cleared = AuditLogEntry::query()->where('action', 'identity.email.undeliverable-cleared')->sole();
    expect($cleared->subject_id)->toBe($user->getKey())
        ->and($cleared->context)->toBe(['previous_reason_code' => 'hard_bounce']);
});

// --- ClearEmailUndeliverable -----------------------------------------------

it('clears a mark and announces it once, with the reason it had', function (): void {
    $this->withBrand();
    $user = User::factory()->undeliverable('operator')->create();
    Event::fake([UserEmailUndeliverableCleared::class]);

    expect(undeliverableDispatch(ClearEmailUndeliverable::class, $user))->toBeTrue()
        ->and(undeliverableDispatch(ClearEmailUndeliverable::class, $user))->toBeFalse();

    $user->refresh();
    expect($user->email_undeliverable_at)->toBeNull()
        ->and($user->email_undeliverable_reason)->toBeNull();

    Event::assertDispatchedTimes(UserEmailUndeliverableCleared::class, 1);
    Event::assertDispatched(UserEmailUndeliverableCleared::class, fn (UserEmailUndeliverableCleared $event): bool => $event->userId === $user->getKey()
        && $event->previousReasonCode === 'operator'
        && $event->actorUserId === null);
});

it('clears only a mark of the named reason when asked to', function (): void {
    $this->withBrand();
    $operatorMark = User::factory()->undeliverable('operator')->create();
    $bounceMark = User::factory()->undeliverable('hard_bounce')->create();

    expect(undeliverableDispatch(ClearEmailUndeliverable::class, $operatorMark, 'hard_bounce'))->toBeFalse()
        ->and($operatorMark->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and(undeliverableDispatch(ClearEmailUndeliverable::class, $bounceMark, 'hard_bounce'))->toBeTrue()
        ->and($bounceMark->fresh()->isEmailUndeliverable())->toBeFalse();
});

// --- authorisation ---------------------------------------------------------

it('refuses both Actions to a person without manage-users, audited, and writes nothing', function (): void {
    $this->withBrand();
    $person = User::factory()->create();
    $target = User::factory()->create();
    $marked = User::factory()->undeliverable()->create();
    $this->actingAs($person);

    expect(fn () => app(ActionDispatcher::class)->dispatch(MarkEmailUndeliverable::class, $target, 'operator', 'x'))
        ->toThrow(AuthorizationDenied::class);
    expect(fn () => app(ActionDispatcher::class)->dispatch(ClearEmailUndeliverable::class, $marked))
        ->toThrow(AuthorizationDenied::class);

    expect($target->fresh()->isEmailUndeliverable())->toBeFalse()
        ->and($marked->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and(DB::table('audit_log_entries')->where('action', 'authorization.denied')->where('actor_id', (string) $person->getKey())->count())->toBe(2);
});

it('lets a person with manage-users act only once the console scope is resolved, and names them in the audit entry', function (): void {
    $this->withBrand();
    [$operator, $admin] = undeliverableConsoleAdmin();
    $user = User::factory()->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    // The capability is held, but no console request resolved a scope: refused.
    expect(fn () => app(ActionDispatcher::class)->dispatch(MarkEmailUndeliverable::class, $user, 'operator', 'Phoned'))
        ->toThrow(AuthorizationDenied::class);
    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();

    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(app(ActionDispatcher::class)->dispatch(MarkEmailUndeliverable::class, $user, 'operator', 'Phoned'))->toBeTrue();

    $entry = AuditLogEntry::query()->where('action', 'identity.email.marked-undeliverable')->sole();
    expect($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->subject_id)->toBe($user->getKey())
        ->and($entry->context)->toBe(['reason_code' => 'operator', 'note' => 'Phoned']);

    expect(app(ActionDispatcher::class)->dispatch(ClearEmailUndeliverable::class, $user))->toBeTrue();
    expect(AuditLogEntry::query()->where('action', 'identity.email.undeliverable-cleared')->sole()->actor_user_id)->toBe($admin->getKey());
});

it('refuses a person whose scope is resolved but who lacks manage-users', function (): void {
    $this->withBrand();
    [$operator, $admin] = undeliverableConsoleAdmin(['platform.access-admin', 'identity.view-users']);
    $user = User::factory()->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(MarkEmailUndeliverable::class, $user, 'operator', 'x'))
        ->toThrow(AuthorizationDenied::class);
    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

// --- GDPR ------------------------------------------------------------------

it('exports both columns and empties them on anonymisation', function (): void {
    $this->withBrand();
    $user = User::factory()->undeliverable('operator')->create();
    $handler = new IdentityGdprHandler;
    $subject = SubjectRef::forUser((string) $user->getKey());

    $export = $handler->exportFor($subject);

    expect($export['account']['email_undeliverable_at'])->toBe($user->email_undeliverable_at->toIso8601String())
        ->and($export['account']['email_undeliverable_reason'])->toBe('operator');

    $handler->delete($subject, DeletionMode::Anonymize);

    $user->refresh();
    expect($user->email_undeliverable_at)->toBeNull()
        ->and($user->email_undeliverable_reason)->toBeNull();

    expect($handler->exportFor($subject)['account']['email_undeliverable_at'])->toBeNull();
});
