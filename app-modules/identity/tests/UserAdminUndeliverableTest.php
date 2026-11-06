<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Events\UserEmailChangedByOperator;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #529: the console shows and sets the "address undeliverable" state, and an
 * address change there goes through the same confirmation the person would
 * go through themselves — on the brand's host, never the console's. Host
 * `admin.undeliv.test`; `undeliverable*` helper names are scoped to this file.
 */
function undeliverableOperator(array $permissions = [
    'platform.access-admin',
    'identity.view-users',
    'identity.manage-users',
]): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.undeliv.test'])->save();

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

    $admin = User::factory()->create(['name' => 'Console Operator', 'email' => 'console@undeliv.test']);
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/** A brand answering on `sxlan.undeliv.test`, with the account as its member. */
function undeliverableBrandMember(User $user): Brand
{
    $operator = Operator::query()->where('admin_host', 'admin.undeliv.test')->sole();
    $brand = Brand::factory()->for($operator)->withDomain('sxlan.undeliv.test')->create(['slug' => 'undeliv-sxlan']);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return $brand;
}

const UNDELIVERABLE_BASE = 'http://admin.undeliv.test/admin/users/';

it('shows the mark on the edit page and is empty for an ordinary account', function (): void {
    $admin = undeliverableOperator();
    $marked = User::factory()->undeliverable()->create();
    $ordinary = User::factory()->create();

    $this->actingAs($admin)
        ->get(UNDELIVERABLE_BASE.$marked->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('user.emailUndeliverableReason', 'hard_bounce')
            ->where('user.emailUndeliverableAt', fn ($at): bool => is_string($at) && $at !== '')
            ->where('canManage', true));

    $this->actingAs($admin)
        ->get(UNDELIVERABLE_BASE.$ordinary->getKey().'/edit')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('user.emailUndeliverableAt', null)
            ->where('user.emailUndeliverableReason', null));
});

it('marks an address as undeliverable with a reason and writes the audit row', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->post(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable', ['reason' => 'Postfach nach Exmatrikulation geloescht'])
        ->assertRedirect();

    $user->refresh();
    expect($user->isEmailUndeliverable())->toBeTrue()
        ->and($user->email_undeliverable_reason)->toBe('operator')
        ->and($user->email_verified_at)->toBeNull();

    $mark = AuditLogEntry::query()->where('action', 'identity.email.marked-undeliverable')->sole();
    expect($mark->subject_id)->toBe($user->getKey())
        ->and($mark->actor_user_id)->toBe($admin->getKey());

    // The operator's note travels with the event into the audit entry.
    expect(json_encode($mark->context))->toContain('Postfach nach Exmatrikulation');
});

it('leaves exactly one in-app notice when the console marks an account on the admin host', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create();
    $brand = undeliverableBrandMember($user);
    identityProjectRecipient($user, (string) $brand->getKey());

    // The admin host has no ambient brand; the notice must still land.
    $this->actingAs($admin)
        ->post(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable', ['reason' => 'Postfach geloescht'])
        ->assertRedirect();

    $notices = InboxNotification::withoutBrandScope()->where('recipient_id', $user->getKey())->get();
    expect($notices)->toHaveCount(1)
        ->and($notices->first()->topic_key)->toBe('identity.email-undeliverable');
});

it('requires a reason to mark', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->post(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable', ['reason' => ''])
        ->assertSessionHasErrors('reason');

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();
});

it('clears the mark and audits it', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->undeliverable()->create();

    $this->actingAs($admin)
        ->delete(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable')
        ->assertRedirect();

    expect($user->fresh()->isEmailUndeliverable())->toBeFalse();

    $entry = AuditLogEntry::query()->where('action', 'identity.email.undeliverable-cleared')->sole();
    expect($entry->subject_id)->toBe($user->getKey())
        ->and($entry->actor_user_id)->toBe($admin->getKey());
});

it('requires manage-users to mark and to clear', function (): void {
    $admin = undeliverableOperator(['platform.access-admin', 'identity.view-users']);
    $user = User::factory()->undeliverable()->create();

    $this->actingAs($admin)
        ->post(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable', ['reason' => 'x'])
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete(UNDELIVERABLE_BASE.$user->getKey().'/undeliverable')
        ->assertForbidden();

    expect($user->fresh()->isEmailUndeliverable())->toBeTrue();
});

it('mails the confirmation link to the new address on the brand host, and opening it there verifies', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->undeliverable()->create(['email' => 'old@undeliv.test']);
    undeliverableBrandMember($user);
    Queue::fake();

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'new@undeliv.test',
            'locale' => '',
            'timezone' => '',
        ])
        ->assertRedirect(UNDELIVERABLE_BASE.$user->getKey().'/edit');

    $user->refresh();
    expect($user->email)->toBe('new@undeliv.test')
        ->and($user->isEmailUndeliverable())->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    $pushed = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.verify-email',
    );
    expect($pushed)->toHaveCount(1)
        ->and($pushed->first()->message->recipientEmail)->toBe('new@undeliv.test');

    $link = $pushed->first()->message->payload->verifyUrl;
    expect(parse_url($link, PHP_URL_HOST))->toBe('sxlan.undeliv.test')
        ->and($link)->not->toContain('admin.undeliv.test');

    // A request on the brand host, the way the person opens the mail.
    $this->app->forgetScopedInstances();
    $this->actingAs($user->fresh())->get($link)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

/**
 * #648: the console changes an address on the person's behalf. On an account
 * that had a confirmed address, the link says the address was changed and
 * names the brand, like the profile form's; following it sends no welcome.
 */
it('sends the change wording for an address the console changes on a confirmed account, and no welcome once confirmed', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create(['email' => 'confirmed-old@undeliv.test']);
    $brand = undeliverableBrandMember($user);
    Queue::fake();

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'confirmed-new@undeliv.test',
            'locale' => '',
            'timezone' => '',
        ])
        ->assertRedirect(UNDELIVERABLE_BASE.$user->getKey().'/edit');

    $byKey = fn (string $key) => Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $key,
    );

    expect($byKey('identity.verify-email'))->toHaveCount(0);

    $links = $byKey('identity.verify-email-change');
    expect($links)->toHaveCount(1)
        ->and($links->first()->message->recipientEmail)->toBe('confirmed-new@undeliv.test')
        ->and($links->first()->message->payload->brandName)->toBe($brand->name)
        ->and(parse_url($links->first()->message->payload->verifyUrl, PHP_URL_HOST))->toBe('sxlan.undeliv.test');

    $this->travel(5)->minutes();
    $this->app->forgetScopedInstances();
    $this->actingAs($user->fresh())->get($links->first()->message->payload->verifyUrl)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($byKey('identity.welcome'))->toHaveCount(0)
        ->and($byKey('identity.email-changed'))->toHaveCount(1);
});

it('marks the new address verified without mail when the operator ticks the box', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create(['email' => 'old@undeliv.test']);
    undeliverableBrandMember($user);
    Queue::fake();

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'new@undeliv.test',
            'locale' => '',
            'timezone' => '',
            'markVerified' => true,
        ])
        ->assertRedirect();

    expect($user->fresh()->email)->toBe('new@undeliv.test')
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
    // No confirmation link to the new address; the old one gets the #748 notice.
    Queue::assertNotPushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->recipientEmail === 'new@undeliv.test');
    Queue::assertPushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->recipientEmail === 'old@undeliv.test'
        && $job->message->templateKey === 'identity.email-changed-old-address');
});

it('audits an address change with actor, old and new address and the verified flag', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create(['email' => 'old@undeliv.test']);

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'new@undeliv.test',
            'locale' => '',
            'timezone' => '',
            'markVerified' => true,
        ])
        ->assertRedirect();

    $entry = AuditLogEntry::query()->where('action', 'identity.email.changed-by-operator')->sole();
    expect($entry->subject_id)->toBe($user->getKey())
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->context)->toBe([
            'old_email' => 'old@undeliv.test',
            'new_email' => 'new@undeliv.test',
            'marked_verified' => true,
        ]);
});

it('writes no address audit entry and sends no mail when only the name changes', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create();
    Queue::fake();

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => 'Other Name',
            'email' => $user->email,
            'locale' => '',
            'timezone' => '',
            'markVerified' => true,
        ])
        ->assertRedirect();

    expect(AuditLogEntry::query()->where('action', 'identity.email.changed-by-operator')->count())->toBe(0)
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('lets the operator set a real address on a placeholder account the same way', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->unverified()->create(['email' => 'steam-76561198000000529@pending.invalid', 'password' => null]);
    undeliverableBrandMember($user);
    Queue::fake();

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'erika@undeliv.test',
            'locale' => '',
            'timezone' => '',
        ])
        ->assertRedirect();

    Queue::assertPushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->recipientEmail === 'erika@undeliv.test');
});

it('carries the acting operator and both addresses in the address-change event', function (): void {
    $admin = undeliverableOperator();
    $user = User::factory()->create(['email' => 'old@undeliv.test']);
    Event::fake([UserEmailChangedByOperator::class]);

    $this->actingAs($admin)
        ->put(UNDELIVERABLE_BASE.$user->getKey(), [
            'name' => $user->name,
            'email' => 'new@undeliv.test',
            'locale' => '',
            'timezone' => '',
            'markVerified' => true,
        ])
        ->assertRedirect();

    // The plain Action has no ActorContext; the trait falls back to the
    // authenticated operator.
    Event::assertDispatched(UserEmailChangedByOperator::class, fn (UserEmailChangedByOperator $event): bool => $event->actorUserId === (string) $admin->getKey()
        && $event->oldEmail === 'old@undeliv.test'
        && $event->newEmail === 'new@undeliv.test'
        && $event->markedVerified === true);
});

it('filters the user list to accounts with an undeliverable address and flags the rows', function (): void {
    $admin = undeliverableOperator();
    User::factory()->undeliverable()->create(['email' => 'dead@undeliv.test']);
    User::factory()->create(['email' => 'fine@undeliv.test']);

    $this->actingAs($admin)
        ->get('http://admin.undeliv.test/admin/users?undeliverable=1&search=undeliv.test')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->count('users.data', 1)
            ->where('users.data.0.email', 'dead@undeliv.test')
            ->where('users.data.0.undeliverable', true)
            ->where('filters.undeliverable', '1'));

    $this->actingAs($admin)
        ->get('http://admin.undeliv.test/admin/users?search=undeliv.test&per_page=100')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.undeliverable', null)
            ->where('users.data', fn ($rows): bool => collect($rows)->pluck('undeliverable', 'email')->sortKeys()->all() === [
                'console@undeliv.test' => false,
                'dead@undeliv.test' => true,
                'fine@undeliv.test' => false,
            ]));
});

it('404s a brand user marking, clearing or updating an account outside the console scope', function (): void {
    undeliverableOperator();
    $operator = Operator::query()->where('admin_host', 'admin.undeliv.test')->sole();
    $a = Brand::factory()->for($operator)->create(['slug' => 'undeliv-a']);
    $b = Brand::factory()->for($operator)->create(['slug' => 'undeliv-b']);
    $console = brandConsoleUser($a, ['platform.access-admin', 'identity.view-users', 'identity.manage-users']);

    $stranger = User::factory()->create(['email' => 'stranger@undeliv.test']);
    BrandMembership::factory()->create(['user_id' => $stranger->getKey(), 'brand_id' => $b->getKey()]);
    $marked = User::factory()->undeliverable()->create();
    BrandMembership::factory()->create(['user_id' => $marked->getKey(), 'brand_id' => $b->getKey()]);

    $this->actingAs($console);
    $this->post(UNDELIVERABLE_BASE.$stranger->getKey().'/undeliverable', ['reason' => 'nope'])->assertNotFound();
    $this->delete(UNDELIVERABLE_BASE.$marked->getKey().'/undeliverable')->assertNotFound();
    $this->put(UNDELIVERABLE_BASE.$marked->getKey(), [
        'name' => $marked->name,
        'email' => 'other@undeliv.test',
        'locale' => '',
        'timezone' => '',
    ])->assertNotFound();

    expect($stranger->fresh()->isEmailUndeliverable())->toBeFalse()
        ->and($marked->fresh()->isEmailUndeliverable())->toBeTrue()
        ->and($marked->fresh()->email)->not->toBe('other@undeliv.test');
});
