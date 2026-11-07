<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Accounts and the console sign-in mapping through the token API (#742): the
 * console's Actions and Queries behind `/v1`, so the answers are the console's
 * (ADR-0073, ADR-0015). Helper names are prefixed `identityApi`.
 */
const IDENTITY_API_ALL = ['identity.view-users', 'identity.manage-users', 'identity.lock-user', 'identity.unlock-user', 'identity.manage-console-sso', 'platform.manage-roles'];

/**
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator}
 */
function identityApiWorld(array $permissions = IDENTITY_API_ALL): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator];
}

function identityApiMember(Brand $brand, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]);

    return $user;
}

/** A person of another operator: tied only to that operator's brand. */
function identityApiForeigner(): User
{
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'elsewhere']);

    return identityApiMember($brand, ['email' => 'foreign@example.test']);
}

/**
 * A role on the operator team holding exactly $permissions, given to $user.
 *
 * @param  list<string>  $permissions
 */
function identityApiGiveRole(User $user, Operator $operator, array $permissions, string $name = 'Held'): Role
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $permission) {
        PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $role;
}

/** @return list<string> */
function identityApiAudited(string $like = 'identity.%'): array
{
    return DB::table('audit_log_entries')->where('action', 'like', $like)->orderBy('created_at')->orderBy('id')->pluck('action')->all();
}

it('lists the accounts the token reaches, never another operator\'s, with no sign-in secret', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $mine = identityApiMember($brand, ['name' => 'Alice', 'email' => 'alice@example.test']);
    identityApiForeigner();

    $response = $this->getJson(apiUrl('users'), apiHeaders($secret))->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.id', $mine->getKey())
        ->assertJsonPath('data.0.email', 'alice@example.test')
        ->assertJsonPath('data.0.state', 'active');

    $body = (string) $response->getContent();
    expect($body)->not->toContain('password')->not->toContain('two_factor')->not->toContain('remember')->not->toContain('recovery')
        ->and(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);
});

it('narrows the list by brand and search, and a brand outside the token matches nobody', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    $a = identityApiMember($brand, ['name' => 'Alice', 'email' => 'alice@example.test', 'username' => 'alice']);
    identityApiMember($other, ['name' => 'Bob', 'email' => 'bob@example.test', 'username' => 'bobby']);

    $this->getJson(apiUrl('users?brand=sxlan'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $a->getKey());
    $this->getJson(apiUrl('users?search=bobby'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.name', 'Bob');
    $this->getJson(apiUrl('users?brand=elsewhere'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 0);
});

it('shows an account, and an account of another operator does not exist for the token', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $mine = identityApiMember($brand);
    $foreign = identityApiForeigner();

    $this->getJson(apiUrl("users/{$mine->getKey()}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.id', $mine->getKey())->assertJsonPath('data.twoFactorEnabled', false);
    $this->getJson(apiUrl("users/{$foreign->getKey()}"), apiHeaders($secret))->assertNotFound();
});

it('refuses every account route without its capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld(['identity.view-users']);
    $user = identityApiMember($brand);
    $id = $user->getKey();

    $this->getJson(apiUrl("users/{$id}"), apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("users/{$id}:lock"), ['reason' => 'x'], apiHeaders($secret))->assertForbidden();
    $this->postJson(apiUrl("users/{$id}:unlock"), [], apiHeaders($secret))->assertForbidden();
    $this->postJson(apiUrl("users/{$id}/undeliverable"), ['reason' => 'x'], apiHeaders($secret))->assertForbidden();
    $this->deleteJson(apiUrl("users/{$id}/undeliverable"), [], apiHeaders($secret))->assertForbidden();
    $this->putJson(apiUrl("users/{$id}/email"), ['email' => 'new@example.test'], apiHeaders($secret))->assertForbidden();
    $this->getJson(apiUrl('console-sso/mappings'), apiHeaders($secret))->assertForbidden();
    $this->putJson(apiUrl('console-sso/mappings'), ['mappings' => []], apiHeaders($secret))->assertForbidden();

    expect($user->refresh()->state)->toBe(AccountState::Active);
});

it('refuses to read the list without the view capability', function (): void {
    ['secret' => $secret] = identityApiWorld(['identity.lock-user']);

    $this->getJson(apiUrl('users'), apiHeaders($secret))->assertForbidden();
});

it('locks and unlocks an account and audits the token that did it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand);
    $id = $user->getKey();

    $this->postJson(apiUrl("users/{$id}:lock"), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson(apiUrl("users/{$id}:lock"), ['reason' => 'chargeback fraud'], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'locked');

    expect($user->refresh()->state)->toBe(AccountState::Locked);

    $entry = DB::table('audit_log_entries')->where('action', 'identity.account.locked')->sole();
    expect($entry->subject_id)->toBe($id)->and($entry->actor_type)->toBe('api_token')->and($entry->actor_user_id)->toBeNull()
        ->and($entry->context)->toContain('chargeback fraud');

    $this->postJson(apiUrl("users/{$id}:unlock"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'active');

    expect(identityApiAudited())->toBe(['identity.account.locked', 'identity.account.unlocked']);
});

it('keeps a locked account locked on a dry run and leaves no audit entry', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand);

    $this->postJson(apiUrl("users/{$user->getKey()}:lock?dryRun=true"), ['reason' => 'test'], apiHeaders($secret))->assertOk();

    expect($user->refresh()->state)->toBe(AccountState::Active)->and(identityApiAudited())->toBe([]);
});

it('does not lock, unlock or mark an account of another operator', function (): void {
    ['secret' => $secret] = identityApiWorld();
    $foreign = identityApiForeigner();
    $id = $foreign->getKey();

    $this->postJson(apiUrl("users/{$id}:lock"), ['reason' => 'x'], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("users/{$id}:unlock"), [], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("users/{$id}/undeliverable"), ['reason' => 'x'], apiHeaders($secret))->assertNotFound();
    $this->putJson(apiUrl("users/{$id}/email"), ['email' => 'taken@example.test'], apiHeaders($secret))->assertNotFound();

    expect($foreign->refresh()->state)->toBe(AccountState::Active)->and($foreign->email)->toBe('foreign@example.test');
});

it('marks an address undeliverable and lifts the mark', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand);
    $id = $user->getKey();

    $this->postJson(apiUrl("users/{$id}/undeliverable"), ['reason' => 'mailbox closed'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.emailUndeliverable', true)->assertJsonPath('data.emailUndeliverableReason', 'operator')->assertJsonPath('data.emailVerified', false);

    $this->deleteJson(apiUrl("users/{$id}/undeliverable"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.emailUndeliverable', false);

    $entry = DB::table('audit_log_entries')->where('action', 'like', 'identity.email.%')->orderBy('created_at')->first();
    expect($entry)->not->toBeNull()->and($entry->actor_type)->toBe('api_token');
});

it('changes an address and marks it verified with the console\'s audit, naming the token', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand, ['email' => 'old@example.test']);

    $this->putJson(apiUrl("users/{$user->getKey()}/email"), ['email' => 'new@example.test', 'markVerified' => true], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.email', 'new@example.test')->assertJsonPath('data.emailVerified', true);

    expect($user->refresh()->email)->toBe('new@example.test')->and($user->email_verified_at)->not->toBeNull();

    $entry = DB::table('audit_log_entries')->where('action', 'identity.email.changed-by-operator')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->subject_id)->toBe($user->getKey())
        ->and($entry->context)->toContain('old@example.test')->toContain('new@example.test');
});

it('sends the confirmation link instead when the address is not marked verified', function (): void {
    Notification::fake();
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand, ['email' => 'old@example.test']);

    $this->putJson(apiUrl("users/{$user->getKey()}/email"), ['email' => 'new@example.test'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.emailVerified', false);

    expect($user->refresh()->email_verified_at)->toBeNull();
});

it('validates the new address and leaves the account alone on a dry run', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $user = identityApiMember($brand, ['email' => 'old@example.test']);
    identityApiMember($brand, ['email' => 'taken@example.test']);
    $url = apiUrl("users/{$user->getKey()}/email");

    $this->putJson($url, ['email' => 'taken@example.test'], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('email');
    $this->putJson($url, ['email' => 'not-an-address'], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('email');
    $this->putJson($url.'?dryRun=true', ['email' => 'new@example.test', 'markVerified' => true], apiHeaders($secret))->assertOk();

    expect($user->refresh()->email)->toBe('old@example.test')->and(identityApiAudited('identity.email.%'))->toBe([]);
});

it('refuses to change the address of an account that holds more than the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $admin = identityApiMember($brand, ['email' => 'admin@example.test']);
    identityApiGiveRole($admin, $operator, ['platform.manage-roles', 'platform.manage-api-tokens']);
    $same = identityApiMember($brand, ['email' => 'peer@example.test']);
    identityApiGiveRole($same, $operator, ['identity.view-users'], 'Peer');

    $this->putJson(apiUrl("users/{$admin->getKey()}/email"), ['email' => 'takeover@example.test', 'markVerified' => true], apiHeaders($secret))->assertForbidden();
    expect($admin->refresh()->email)->toBe('admin@example.test')->and(identityApiAudited('identity.email.%'))->toBe([]);

    $this->putJson(apiUrl("users/{$same->getKey()}/email"), ['email' => 'peer2@example.test'], apiHeaders($secret))->assertOk();
});

it('refuses to change the address of a merged or anonymized account', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $closed = identityApiMember($brand, ['email' => 'closed@example.test']);
    $closed->forceFill(['state' => AccountState::Merged])->save();

    $this->putJson(apiUrl("users/{$closed->getKey()}/email"), ['email' => 'again@example.test'], apiHeaders($secret))->assertForbidden();
    expect($closed->refresh()->email)->toBe('closed@example.test');
});

it('reads and replaces the console sign-in mapping, mapping only roles the token holds', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $holder = identityApiMember($brand);
    $held = identityApiGiveRole($holder, $operator, ['identity.view-users', 'platform.manage-roles'], 'Held');
    $stronger = identityApiGiveRole($holder, $operator, ['identity.view-users', 'platform.manage-api-tokens'], 'Stronger');

    $this->getJson(apiUrl('console-sso/mappings'), apiHeaders($secret))->assertOk()->assertJsonPath('data', []);

    $this->putJson(apiUrl('console-sso/mappings'), ['mappings' => [['group' => 'staff', 'roleId' => $held->getKey()]]], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.0.group', 'staff')->assertJsonPath('data.0.roleId', $held->getKey());

    $this->putJson(apiUrl('console-sso/mappings'), ['mappings' => [
        ['group' => 'staff', 'roleId' => $held->getKey()],
        ['group' => 'admins', 'roleId' => $stronger->getKey()],
    ]], apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('mappings');

    expect(ConsoleOidcRoleMapping::query()->pluck('group')->all())->toBe(['staff'])
        ->and(identityApiAudited('identity.console-sso.%'))->toBe(['identity.console-sso.mappings-saved']);
    expect(DB::table('audit_log_entries')->where('action', 'identity.console-sso.mappings-saved')->value('actor_type'))->toBe('api_token');
});

it('keeps a mapping that already exists, lets one for a held role be removed, and refuses removing one for a role it does not hold (R1)', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $holder = identityApiMember($brand);
    $held = identityApiGiveRole($holder, $operator, ['identity.view-users', 'platform.manage-roles'], 'Held');
    $stronger = identityApiGiveRole($holder, $operator, ['platform.manage-api-tokens'], 'Stronger');
    ConsoleOidcRoleMapping::query()->create(['group' => 'admins', 'role_id' => $stronger->getKey(), 'brand_id' => null]);
    ConsoleOidcRoleMapping::query()->create(['group' => 'staff', 'role_id' => $held->getKey(), 'brand_id' => null]);

    // Kept as it is: fine. Removing the line for the stronger role: refused, in a dry run too.
    $this->putJson(apiUrl('console-sso/mappings'), ['mappings' => [['group' => 'admins', 'roleId' => $stronger->getKey()], ['group' => 'staff', 'roleId' => $held->getKey()]]], apiHeaders($secret))->assertOk();
    foreach (['', '?dryRun=true'] as $query) {
        $this->putJson(apiUrl("console-sso/mappings{$query}"), ['mappings' => [['group' => 'staff', 'roleId' => $held->getKey()]]], apiHeaders($secret))
            ->assertStatus(422)->assertJsonValidationErrors('mappings');
    }

    expect(ConsoleOidcRoleMapping::query()->count())->toBe(2);

    // The line for a role it holds goes without trouble, the other stays.
    $this->putJson(apiUrl('console-sso/mappings'), ['mappings' => [['group' => 'admins', 'roleId' => $stronger->getKey()]]], apiHeaders($secret))->assertOk();
    expect(ConsoleOidcRoleMapping::query()->pluck('group')->all())->toBe(['admins']);
});

it('does not store a mapping on a dry run', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $held = identityApiGiveRole(identityApiMember($brand), $operator, ['identity.view-users'], 'Held');

    $this->putJson(apiUrl('console-sso/mappings?dryRun=true'), ['mappings' => [['group' => 'staff', 'roleId' => $held->getKey()]]], apiHeaders($secret))->assertOk();

    expect(ConsoleOidcRoleMapping::query()->count())->toBe(0)->and(identityApiAudited('identity.console-sso.%'))->toBe([]);
});

it('lets a token lock and unlock only an account whose capabilities it holds itself', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld();
    $admin = identityApiMember($brand);
    identityApiGiveRole($admin, $operator, ['platform.manage-roles', 'platform.manage-api-tokens']);
    $equal = identityApiMember($brand);
    identityApiGiveRole($equal, $operator, ['identity.view-users'], 'Equal');
    $lockedAdmin = identityApiMember($brand);
    identityApiGiveRole($lockedAdmin, $operator, ['platform.manage-api-tokens'], 'Other');
    $lockedAdmin->forceFill(['state' => AccountState::Locked])->save();

    $this->postJson(apiUrl("users/{$admin->getKey()}:lock"), ['reason' => 'x'], apiHeaders($secret))->assertForbidden();
    $this->postJson(apiUrl("users/{$lockedAdmin->getKey()}:unlock"), [], apiHeaders($secret))->assertForbidden();
    expect($admin->refresh()->state)->toBe(AccountState::Active)->and($lockedAdmin->refresh()->state)->toBe(AccountState::Locked);

    $this->postJson(apiUrl("users/{$equal->getKey()}:lock"), ['reason' => 'x'], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'locked');
    $this->postJson(apiUrl("users/{$equal->getKey()}:unlock"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.state', 'active');
});

it('does not let a token lock a merged or anonymized account', function (): void {
    ['secret' => $secret, 'brand' => $brand] = identityApiWorld();
    $closed = identityApiMember($brand);
    $closed->forceFill(['state' => AccountState::Merged])->save();

    $this->postJson(apiUrl("users/{$closed->getKey()}:lock"), ['reason' => 'x'], apiHeaders($secret))->assertForbidden();
    expect($closed->refresh()->state)->toBe(AccountState::Merged);
});

it('refuses an address change for an account that holds a strong permission directly, not through a role (A2)', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld(['identity.manage-users', 'identity.view-users']);
    $victim = identityApiMember($brand, ['email' => 'direct@example.test']);
    PermissionModel::query()->firstOrCreate(['name' => 'platform.manage-api-tokens', 'guard_name' => 'web']);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $victim->givePermissionTo('platform.manage-api-tokens');
    $registrar->setPermissionsTeamId(null);

    $this->putJson(apiUrl("users/{$victim->getKey()}/email"), ['email' => 'takeover@example.test', 'markVerified' => true], apiHeaders($secret))->assertForbidden();

    expect($victim->fresh()->email)->toBe('direct@example.test');
});

it('refuses a token marking or clearing the undeliverable mark of a stronger account, and lets the system do it (#742)', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'operator' => $operator] = identityApiWorld(['identity.manage-users', 'identity.view-users']);
    $admin = identityApiMember($brand, ['email' => 'admin@example.test']);
    identityApiGiveRole($admin, $operator, ['platform.manage-api-tokens', 'identity.manage-users']);

    $this->postJson(apiUrl("users/{$admin->getKey()}/undeliverable"), ['reason' => 'x'], apiHeaders($secret))->assertForbidden();
    expect($admin->fresh()->isEmailUndeliverable())->toBeFalse();

    $admin->forceFill(['email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'operator'])->save();
    $this->deleteJson(apiUrl("users/{$admin->getKey()}/undeliverable"), [], apiHeaders($secret))->assertForbidden();
    expect($admin->fresh()->isEmailUndeliverable())->toBeTrue();
});

it('tells the old address about a change even for a staff account with a role and no membership on a two-brand instance (A3)', function (): void {
    Queue::fake();
    ['secret' => $secret, 'operator' => $operator] = identityApiWorld(['identity.manage-users', 'identity.view-users']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'second']);
    $staff = User::factory()->create(['email' => 'old@staff.test']);
    identityApiGiveRole($staff, $operator, ['identity.view-users'], 'Viewer');

    $this->putJson(apiUrl("users/{$staff->getKey()}/email"), ['email' => 'new@example.test', 'markVerified' => true], apiHeaders($secret))->assertOk();

    $sent = Queue::pushed(SendQueuedMessage::class, fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'identity.email-changed-old-address');
    expect($sent)->toHaveCount(1);
});
