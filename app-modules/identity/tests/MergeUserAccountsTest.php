<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #81: an operator-performed merge, `ManageUsers`-gated the same as the rest
 * of account administration. See `Actions\MergeUserAccounts`'s docblock for
 * why this is an operator action rather than self-service, which account
 * survives, and what moves and what stays.
 */
function mergeAdminOperator(array $permissions = [
    'platform.access-admin',
    'identity.view-users',
    'identity.manage-users',
]): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.mergeusers.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'User Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/**
 * A brand of the merge admin's own operator. `Brand::factory()` reuses the
 * FIRST operator in the database, which is not the admin's once another
 * operator exists, and the #370 scope guard (rightly) hides accounts tied
 * only to another operator's brands.
 */
function mergeAdminBrand(): Brand
{
    return Brand::factory()
        ->for(Operator::query()->where('admin_host', 'admin.mergeusers.test')->firstOrFail())
        ->create();
}

function mergedMailPushed(string $templateKey): array
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    )->all();
}

/**
 * `AuthMailer::resolveBrandId()` falls back to the account's own earliest
 * `BrandMembership` off the operator admin host (ADR-0029: no ambient brand
 * there) — this stands in for what `RecordBrandMembership` writes on a real
 * login, which a factory-created account never went through.
 */
function givenAMergeTestBrandMembership(User $user, Brand $brand): void
{
    (new BrandMembership(['user_id' => $user->getKey(), 'first_seen_at' => now()]))
        ->forceFill(['brand_id' => $brand->getKey()])
        ->save();
}

it('merges the closed account into the survivor: identities move, credentials are cleared, and both are notified', function (): void {
    $admin = mergeAdminOperator();
    Event::fake([AccountsMerged::class]);
    Queue::fake();

    $brand = mergeAdminBrand();
    $survivor = User::factory()->create(['email' => 'survivor@mergeusers.test']);
    $closed = User::factory()->create(['email' => 'closed@mergeusers.test']);
    givenAMergeTestBrandMembership($survivor, $brand);
    givenAMergeTestBrandMembership($closed, $brand);
    SocialIdentity::factory()->for($closed)->create(['provider' => 'steam', 'provider_user_id' => '76561198000000200']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'closed@mergeusers.test',
        ])
        ->assertRedirect();

    $survivor->refresh();
    $closed->refresh();

    expect($survivor->state)->toBe(AccountState::Active)
        ->and($survivor->socialIdentities()->where('provider', 'steam')->exists())->toBeTrue()
        ->and($closed->state)->toBe(AccountState::Merged)
        ->and($closed->merged_into_user_id)->toBe($survivor->getKey())
        ->and($closed->password)->toBeNull()
        ->and($closed->two_factor_secret)->toBeNull()
        // Left alone, deliberately (Actions\MergeUserAccounts docblock): the
        // address stays reserved and the row stays a legible audit trail.
        ->and($closed->email)->toBe('closed@mergeusers.test')
        ->and($closed->name)->not->toBeNull();

    Event::assertDispatched(
        AccountsMerged::class,
        fn (AccountsMerged $event): bool => $event->survivingUserId === $survivor->getKey()
            && $event->mergedUserId === $closed->getKey()
            && $event->performedByUserId === $admin->getKey(),
    );

    $survivorMail = mergedMailPushed('identity.account-merged-survivor');
    expect($survivorMail)->toHaveCount(1);
    expect($survivorMail[0]->message->recipientId)->toBe($survivor->getKey());
    expect($survivorMail[0]->message->payload->toArray()['otherEmail'])->toBe('closed@mergeusers.test');

    $closedMail = mergedMailPushed('identity.account-merged-closed');
    expect($closedMail)->toHaveCount(1);
    expect($closedMail[0]->message->recipientId)->toBe($closed->getKey());
    expect($closedMail[0]->message->payload->toArray()['survivorEmail'])->toBe('survivor@mergeusers.test');
});

it('refuses to merge an account into itself', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create(['email' => 'solo@mergeusers.test']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'solo@mergeusers.test',
        ])
        ->assertSessionHasErrors('email');

    expect($survivor->refresh()->state)->toBe(AccountState::Active);
});

it('refuses to merge in an address that names no account', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'nobody-here@mergeusers.test',
        ])
        ->assertSessionHasErrors('email');
});

it('refuses to merge in an account that was already merged elsewhere', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();
    $elsewhere = User::factory()->create();
    $alreadyMerged = User::factory()->merged($elsewhere)->create(['email' => 'already-merged@mergeusers.test']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'already-merged@mergeusers.test',
        ])
        ->assertSessionHasErrors('email');

    expect($alreadyMerged->refresh()->merged_into_user_id)->toBe($elsewhere->getKey());
});

it('refuses to merge into a survivor that is not active', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->locked()->create();
    $other = User::factory()->create(['email' => 'other@mergeusers.test']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'other@mergeusers.test',
        ])
        ->assertSessionHasErrors('email');

    expect($other->refresh()->state)->toBe(AccountState::Active);
});

/**
 * `social_identities` carries a `(user_id, provider)` unique index — without
 * this guard the merge would either silently orphan one Steam connection or
 * fail with a raw constraint violation instead of a field error.
 */
it('refuses to merge when both accounts have the same provider connected', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();
    $other = User::factory()->create(['email' => 'other-steam@mergeusers.test']);

    SocialIdentity::factory()->for($survivor)->create(['provider' => 'steam', 'provider_user_id' => '76561198000000301']);
    SocialIdentity::factory()->for($other)->create(['provider' => 'steam', 'provider_user_id' => '76561198000000302']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'other-steam@mergeusers.test',
        ])
        ->assertSessionHasErrors('email');

    expect($survivor->refresh()->state)->toBe(AccountState::Active)
        ->and($other->refresh()->state)->toBe(AccountState::Active)
        ->and($survivor->socialIdentities()->count())->toBe(1)
        ->and($other->socialIdentities()->count())->toBe(1);
});

it('names single sign-on by its label, not by the provider key, when both accounts hold one', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();
    $other = User::factory()->create(['email' => 'other-oidc@mergeusers.test']);

    SocialIdentity::factory()->for($survivor)->create(['provider' => 'oidc', 'provider_user_id' => 'https://idp.test/|one']);
    SocialIdentity::factory()->for($other)->create(['provider' => 'oidc', 'provider_user_id' => 'https://idp.test/|two']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'other-oidc@mergeusers.test',
        ])
        ->assertSessionHasErrors(['email' => __('Both accounts have :provider connected — disconnect one before merging.', ['provider' => 'Single Sign-On'])]);
});

it('requires manage-users to merge accounts', function (): void {
    $admin = mergeAdminOperator(permissions: [
        'platform.access-admin',
        'identity.view-users',
    ]);
    $survivor = User::factory()->create();
    $other = User::factory()->create(['email' => 'gated@mergeusers.test']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", [
            'email' => 'gated@mergeusers.test',
        ])
        ->assertForbidden();

    expect($other->refresh()->state)->toBe(AccountState::Active);
});

it("shows the survivor's edit page which accounts it absorbed", function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();
    $closed = User::factory()->merged($survivor)->create(['email' => 'absorbed@mergeusers.test']);

    $this->actingAs($admin)
        ->get("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/users/Edit')
            ->where('user.mergedInto', null)
            ->where('mergedAccounts.0.id', $closed->getKey())
            ->where('mergedAccounts.0.email', 'absorbed@mergeusers.test'));
});

it("shows a merged account's edit page which account absorbed it", function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create(['email' => 'kept@mergeusers.test']);
    $closed = User::factory()->merged($survivor)->create();

    $this->actingAs($admin)
        ->get("http://admin.mergeusers.test/admin/users/{$closed->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/users/Edit')
            ->where('user.state', 'merged')
            ->where('user.mergedInto.id', $survivor->getKey())
            ->where('user.mergedInto.email', 'kept@mergeusers.test'));
});

it('previews what a merge would move without merging', function (): void {
    $admin = mergeAdminOperator();
    Queue::fake();
    $survivor = User::factory()->create();
    $closed = User::factory()->create(['email' => 'preview@mergeusers.test']);
    givenAMergeTestBrandMembership($closed, mergeAdminBrand());

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge/preview", ['email' => 'preview@mergeusers.test'])
        ->assertRedirect()
        ->assertSessionHas('accountMergePreview', fn (array $preview): bool => $preview['email'] === 'preview@mergeusers.test'
            && $preview['dryRun'] === true
            && $preview['moved'] === [['module' => 'identity', 'what' => 'Brand memberships', 'count' => 1]]);

    expect($closed->refresh()->state)->toBe(AccountState::Active)
        ->and(BrandMembership::withoutBrandScope()->where('user_id', $closed->getKey())->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('hands the flashed preview and result to the edit page', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();
    $preview = ['email' => 'flash@mergeusers.test', 'dryRun' => true, 'moved' => [['module' => 'identity', 'what' => 'Brand memberships', 'count' => 1]], 'conflicts' => []];

    $this->actingAs($admin)
        ->withSession(['accountMergePreview' => $preview])
        ->get("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/users/Edit')
            ->where('mergePreview', $preview)
            ->where('mergeResult', null));
});

it('refuses a preview for an address that names no account', function (): void {
    $admin = mergeAdminOperator();
    $survivor = User::factory()->create();

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge/preview", ['email' => 'nobody@mergeusers.test'])
        ->assertSessionHasErrors('email');
});

it('requires manage-users to preview a merge', function (): void {
    $admin = mergeAdminOperator(permissions: ['platform.access-admin', 'identity.view-users']);
    $survivor = User::factory()->create();
    User::factory()->create(['email' => 'gated-preview@mergeusers.test']);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge/preview", ['email' => 'gated-preview@mergeusers.test'])
        ->assertForbidden();
});

it('flashes what moved after the merge', function (): void {
    $admin = mergeAdminOperator();
    Queue::fake();
    $brand = mergeAdminBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create(['email' => 'moved@mergeusers.test']);
    givenAMergeTestBrandMembership($survivor, $brand);
    givenAMergeTestBrandMembership($closed, $brand);

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", ['email' => 'moved@mergeusers.test'])
        ->assertRedirect()
        ->assertSessionHas('accountMergeResult', fn (array $result): bool => $result['email'] === 'moved@mergeusers.test'
            && $result['dryRun'] === false
            && $result['conflicts'][0]['what'] === 'Brand membership on the same brand');

    expect($closed->refresh()->state)->toBe(AccountState::Merged);
});

it('tells the edit page an operator who may manage users can merge', function (): void {
    $survivor = User::factory()->create();

    $this->actingAs(mergeAdminOperator())
        ->get("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canMerge', true));
});

it('tells the edit page a view-only operator cannot merge', function (): void {
    $survivor = User::factory()->create();
    $viewer = mergeAdminOperator(permissions: ['platform.access-admin', 'identity.view-users']);

    $this->actingAs($viewer)
        ->get("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canMerge', false));
});

it('hides an account known only to another operator from the merge and its preview (#370)', function (): void {
    $admin = mergeAdminOperator();
    $foreign = Brand::factory()->for(Operator::factory()->create())->create();

    $survivor = User::factory()->create(['email' => 'foreign-survivor@mergeusers.test']);
    $closed = User::factory()->create(['email' => 'foreign-closed@mergeusers.test']);
    givenAMergeTestBrandMembership($survivor, $foreign);
    givenAMergeTestBrandMembership($closed, $foreign);

    $own = User::factory()->create();
    givenAMergeTestBrandMembership($own, mergeAdminBrand());

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$survivor->getKey()}/merge", ['email' => $own->email])
        ->assertNotFound();

    $this->actingAs($admin)
        ->post("http://admin.mergeusers.test/admin/users/{$own->getKey()}/merge", ['email' => $closed->email])
        ->assertSessionHasErrors('email');

    expect($closed->refresh()->state)->toBe(AccountState::Active);
});
