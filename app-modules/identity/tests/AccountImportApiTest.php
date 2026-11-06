<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\PermissionCatalog;

/**
 * Granting a role needs every capability in it (#734), so the token that
 * imports "Brand Admin" holders holds all of a brand role's capabilities.
 */
function accountImportFixture(?array $permissions = null): array
{
    $catalog = app(PermissionCatalog::class);
    $permissions ??= array_values(array_unique(['platform.import-data', 'platform.manage-roles', ...array_diff($catalog->all(), $catalog->operatorOnly())]));

    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    Artisan::call('permissions:sync');

    return [$brand, $secret];
}

function accountItem(array $overrides = []): array
{
    return [
        'reference' => 'user:973',
        'username' => 'mawiguko',
        'name' => 'Markus K',
        'email' => 'Markus@Example.test',
        'passwordHash' => '$2y$04$'.str_repeat('a', 53),
        'createdAt' => '2021-12-14T21:57:56Z',
        'firstSeenAt' => '2020-01-02T03:04:05Z',
        'steam' => ['providerUserId' => '76561197960287930', 'nickname' => 'mk', 'avatarUrl' => null, 'linkedAt' => '2021-12-15T10:00:00Z'],
        'roles' => ['platform.brand-admin'],
        ...$overrides,
    ];
}

/** @return list<string> */
function importedRoleKeys(User $user): array
{
    return DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
        ->where('m.model_id', $user->getKey())->pluck('r.default_key')->all();
}

function importAccounts(object $test, string $secret, array $items): TestResponse
{
    return $test->postJson(apiUrl('brands/sxlan/imports/accounts?source=eventula'), ['items' => $items], apiHeaders($secret));
}

it('imports an account with lowercased e-mail, backdated dates, Steam and role', function (): void {
    [$brand, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['firstSeenAt' => null])])
        ->assertOk()->assertJsonPath('data.0.status', 'created');

    $user = User::query()->where('username', 'mawiguko')->sole();

    expect($user->email)->toBe('markus@example.test')
        ->and($user->created_at->toIso8601ZuluString())->toBe('2021-12-14T21:57:56Z')
        ->and($user->email_verified_at->toIso8601ZuluString())->toBe('2021-12-14T21:57:56Z')
        ->and($user->locale)->toBeNull()
        ->and($user->getRawOriginal('password'))->toBe('$2y$04$'.str_repeat('a', 53))
        ->and(BrandMembership::query()->where('user_id', $user->getKey())->sole()->first_seen_at->toIso8601ZuluString())->toBe('2021-12-14T21:57:56Z')
        ->and($user->socialIdentities()->sole()->linked_at->toIso8601ZuluString())->toBe('2021-12-15T10:00:00Z')
        ->and(importedRoleKeys($user))->toBe(['platform.brand-admin']);
});

it('defaults the Steam link time to the creation time and honours firstSeenAt', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['steam' => ['providerUserId' => '76561197960287930', 'nickname' => null, 'avatarUrl' => null, 'linkedAt' => null]])])
        ->assertJsonPath('data.0.status', 'created');

    $user = User::query()->where('username', 'mawiguko')->sole();

    expect($user->socialIdentities()->sole()->linked_at->toIso8601ZuluString())->toBe('2021-12-14T21:57:56Z')
        ->and(BrandMembership::query()->where('user_id', $user->getKey())->sole()->first_seen_at->toIso8601ZuluString())->toBe('2020-01-02T03:04:05Z');
});

it('answers existing on a repeat and inside the same batch', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(), accountItem()])
        ->assertJsonPath('data.0.status', 'created')->assertJsonPath('data.1.status', 'existing');
    importAccounts($this, $secret, [accountItem()])
        ->assertJsonPath('data.0.status', 'existing');

    expect(User::query()->where('username', 'mawiguko')->count())->toBe(1);
});

it('gives an account without e-mail an unverified placeholder address', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['email' => null])]);

    $user = User::query()->where('username', 'mawiguko')->sole();
    expect($user->email)->toBe('steam-76561197960287930@pending.invalid')->and($user->email_verified_at)->toBeNull();
});

it('refuses a bcrypt cost above the configured rounds', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['passwordHash' => '$2y$12$'.str_repeat('a', 53)])])
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.code', 'validation_failed');

    expect(User::query()->where('username', 'mawiguko')->exists())->toBeFalse();
});

it('fails an item whose e-mail belongs to an account without this reference', function (): void {
    [, $secret] = accountImportFixture();
    User::factory()->create(['email' => 'markus@example.test', 'username' => 'someone']);

    importAccounts($this, $secret, [accountItem()])
        ->assertJsonPath('data.0.status', 'failed')
        ->assertJsonPath('data.0.problem.code', 'validation_failed')
        ->assertJsonPath('data.0.problem.detail', fn (string $detail): bool => str_contains($detail, 'platform:register-external-references'));

    expect(User::query()->where('email', 'markus@example.test')->count())->toBe(1);
});

it('fails an item with an unknown role and rolls the account back', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['roles' => ['platform.nonsense']])])
        ->assertJsonPath('data.0.status', 'failed')
        ->assertJsonPath('data.0.problem.detail', fn (string $detail): bool => str_contains($detail, 'roles:sync'));

    expect(User::query()->where('username', 'mawiguko')->exists())->toBeFalse();
});

it('fails an item with a missing creation time without importing it', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['createdAt' => null])])
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.code', 'validation_failed');
});

it('sends no mail while importing', function (): void {
    [, $secret] = accountImportFixture();
    Queue::fake();

    importAccounts($this, $secret, [accountItem()])->assertJsonPath('data.0.status', 'created');

    Queue::assertNotPushed(SendQueuedMessage::class);
    expect(MessageRecord::withoutBrandScope()->count())->toBe(0);
});

it('links a Steam identity to an imported account afterwards', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem(['steam' => null])]);

    $this->postJson(apiUrl('brands/sxlan/imports/accounts/user:973/social-identities?source=eventula'), [
        'providerUserId' => '76561197960287930', 'nickname' => 'mk', 'avatarUrl' => null, 'linkedAt' => '2022-01-01T00:00:00Z',
    ], apiHeaders($secret))->assertOk();

    expect(User::query()->where('username', 'mawiguko')->sole()->socialIdentities()->sole()->linked_at->toIso8601ZuluString())->toBe('2022-01-01T00:00:00Z');
});

it('answers 404 for a social identity on an unknown reference', function (): void {
    [, $secret] = accountImportFixture();

    $this->postJson(apiUrl('brands/sxlan/imports/accounts/user:1/social-identities?source=eventula'), ['providerUserId' => '1'], apiHeaders($secret))
        ->assertNotFound();
});

it('assigns roles to an imported account afterwards and refuses an unknown key', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem(['roles' => []])]);

    $this->putJson(apiUrl('brands/sxlan/imports/accounts/user:973/roles?source=eventula'), ['roles' => ['platform.nonsense']], apiHeaders($secret))
        ->assertUnprocessable();

    $this->putJson(apiUrl('brands/sxlan/imports/accounts/user:973/roles?source=eventula'), ['roles' => ['platform.brand-admin']], apiHeaders($secret))
        ->assertOk();

    expect(importedRoleKeys(User::query()->where('username', 'mawiguko')->sole()))->toBe(['platform.brand-admin']);
});

it('reports an account marked undeliverable as unverified', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem()]);
    $user = User::query()->where('username', 'mawiguko')->sole();
    expect($user->hasVerifiedEmail())->toBeTrue();
    $user->forceFill(['email_undeliverable_at' => now(), 'email_undeliverable_reason' => 'hard_bounce'])->save();

    $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=eventula'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.0.verified', false);
});

it('lists imported accounts by source', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem(), accountItem(['reference' => 'user:974', 'username' => 'other', 'email' => null, 'passwordHash' => null, 'steam' => ['providerUserId' => '76561197960287931', 'nickname' => null, 'avatarUrl' => null, 'linkedAt' => null], 'roles' => []])]);
    User::factory()->create(['username' => 'unrelated']);

    $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=eventula'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.reference', 'user:973')
        ->assertJsonPath('data.0.hasPassword', true)
        ->assertJsonPath('data.0.steamId', '76561197960287930')
        ->assertJsonPath('data.0.verified', true)
        ->assertJsonPath('data.0.member', true)
        ->assertJsonPath('data.0.roles', ['platform.brand-admin'])
        ->assertJsonPath('data.1.hasPassword', false)
        ->assertJsonPath('data.1.verified', false);

    $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=other'), apiHeaders($secret))->assertJsonPath('meta.count', 0);
});

it('dry-runs an import without writing anything', function (): void {
    [, $secret] = accountImportFixture();

    $this->postJson(apiUrl('brands/sxlan/imports/accounts?source=eventula&dryRun=true'), ['items' => [accountItem()]], apiHeaders($secret))
        ->assertOk();

    expect(User::query()->where('username', 'mawiguko')->exists())->toBeFalse();
});

it('summarises the imported accounts', function (): void {
    [$brand, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem(), accountItem(['reference' => 'user:974', 'username' => 'other', 'email' => null, 'passwordHash' => null, 'steam' => ['providerUserId' => '76561197960287931', 'nickname' => null, 'avatarUrl' => null, 'linkedAt' => null], 'roles' => []])]);

    $summary = collect(iterator_to_array(app()->tagged('konventix.import-summary')))
        ->first(fn (ImportSummaryContributor $c): bool => $c->key() === 'accounts');

    expect($summary->summarize((string) $brand->getKey(), now()))->toBe(['imported' => 2, 'withSteam' => 2, 'placeholders' => 1]);
});

it('fails an item whose Steam identity belongs to another account and creates no user', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem()])->assertJsonPath('data.0.status', 'created');

    importAccounts($this, $secret, [accountItem(['reference' => 'user:974', 'username' => 'other', 'email' => 'other@example.test'])])
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.code', 'validation_failed');

    expect(User::query()->where('username', 'other')->exists())->toBeFalse();
});

it('fails an item whose username is taken by an account without this reference, ignoring case', function (): void {
    [, $secret] = accountImportFixture();
    User::factory()->create(['username' => 'MawiGuko']);

    importAccounts($this, $secret, [accountItem()])
        ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.problem.code', 'validation_failed');

    expect(User::query()->where('email', 'markus@example.test')->exists())->toBeFalse();
});

it('never lists a password or hash', function (): void {
    [, $secret] = accountImportFixture();
    importAccounts($this, $secret, [accountItem()]);

    $response = $this->getJson(apiUrl('brands/sxlan/imports/accounts?source=eventula'), apiHeaders($secret))->assertOk();

    $response->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.0.passwordHash');
    expect($response->getContent())->not->toContain('$2y$');
});

it('refuses roles to an import-only token, per item and on PUT roles, and grants nothing', function (): void {
    [, $secret] = accountImportFixture(['platform.import-data']);
    $assigned = DB::table('model_has_roles')->count(); // the token's own role

    importAccounts($this, $secret, [accountItem(['roles' => ['platform.brand-admin']]), accountItem(['reference' => 'user:974', 'username' => 'plain', 'email' => 'p@example.test', 'steam' => null, 'roles' => []])])
        ->assertOk()
        ->assertJsonPath('data.0.status', 'failed')
        ->assertJsonPath('data.0.problem.code', 'forbidden')
        ->assertJsonPath('data.1.status', 'created');

    expect(User::query()->where('username', 'mawiguko')->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->count())->toBe($assigned);

    $this->putJson(apiUrl('brands/sxlan/imports/accounts/user:974/roles?source=eventula'), ['roles' => ['platform.brand-admin']], apiHeaders($secret))
        ->assertForbidden();
    expect(DB::table('model_has_roles')->count())->toBe($assigned);
});

it('lets a token with manage-roles import accounts with roles', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem()])->assertJsonPath('data.0.status', 'created');
    expect(importedRoleKeys(User::query()->where('username', 'mawiguko')->sole()))->toBe(['platform.brand-admin']);
});

it('stores offset timestamps as UTC (verification, first contact, Steam link)', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem([
        'createdAt' => '2021-12-14T23:57:56+02:00',
        'firstSeenAt' => '2020-01-02T05:04:05+02:00',
        'steam' => ['providerUserId' => '76561197960287930', 'nickname' => null, 'avatarUrl' => null, 'linkedAt' => '2021-12-15T12:00:00+02:00'],
        'roles' => [],
    ])])->assertJsonPath('data.0.status', 'created');

    $user = User::query()->where('username', 'mawiguko')->sole();
    expect(DB::table('users')->where('id', $user->getKey())->value('email_verified_at'))->toBe('2021-12-14 21:57:56')
        ->and(DB::table('brand_memberships')->where('user_id', $user->getKey())->value('first_seen_at'))->toBe('2020-01-02 03:04:05')
        ->and(DB::table('social_identities')->where('user_id', $user->getKey())->value('linked_at'))->toBe('2021-12-15 10:00:00');
});

it('never freezes the import clock in the future for an account dated ahead', function (): void {
    [, $secret] = accountImportFixture();

    importAccounts($this, $secret, [accountItem(['createdAt' => '2099-01-01T00:00:00Z', 'firstSeenAt' => null, 'roles' => []])])
        ->assertJsonPath('data.0.status', 'created');

    $user = User::query()->where('username', 'mawiguko')->sole();
    expect($user->created_at->lessThanOrEqualTo(now()))->toBeTrue();
});
