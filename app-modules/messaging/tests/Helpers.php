<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Bounces\VerpToken;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Messaging test helpers
|--------------------------------------------------------------------------
|
| Loaded once per process from tests/Pest.php. Under `--parallel` each worker
| loads only the test files it was handed, so a helper that more than one
| file calls has to live here rather than in a `*Test.php` (.ai/rules/tests.md).
| Names are process-global across every module.
|
*/

/**
 * A member of `$brandId` an announcement wave reaches (#354): the account
 * (created, or `$user` reused for a second brand), a membership stamped with
 * the brand explicitly — the ambient brand may be another one — and the
 * `UserRegistered` projection Messaging's recipient read model is filled
 * from. Returns the user id. Shared by AnnouncementWaveTest, MailQuotaTest,
 * IntentEventListenersTest and the wave summary's tests.
 */
function announcementWaveMember(string $brandId, string $email, ?string $locale, ?User $user = null): string
{
    $user ??= User::factory()->create(['email' => $email, 'locale' => $locale]);

    $membership = new BrandMembership(['user_id' => $user->getKey(), 'first_seen_at' => now()]);
    $membership->forceFill(['brand_id' => $brandId])->save();

    event(new UserRegistered(
        userId: (string) $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return (string) $user->getKey();
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, an
 * audited `authorization.denied` row carrying the Action's class and
 * capability with the person as actor, and the `authorization.denied`
 * WARNING log record (root `assertAuthorizationDeniedLogged()`).
 */
function messagingAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();

    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * A console user holding exactly `$permissions` through one role on the
 * operator team (ADR-0029).
 *
 * @param  list<string>  $permissions
 */
function messagingConsoleUser(Operator $operator, array $permissions): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Messaging console '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $user;
}

/**
 * What the console middleware does for a request: the operator's team for
 * the permission lookup, the person signed in, the console scope resolved.
 */
function messagingConsoleSignIn(Operator $operator, User $user, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    if ($resolveScope) {
        app(ConsoleScope::class)->resolve($operator, $user);
    }
}

/**
 * A log row planted directly on a brand: the admin host resolves none, so the
 * row is stamped explicitly rather than through the ambient BrandContext.
 *
 * @param  array<string, mixed>  $attributes
 */
function messagingLogRow(Brand $brand, array $attributes = []): MessageRecord
{
    $record = MessageRecord::factory()->make($attributes);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

/**
 * #562: one file of the bounce corpus (`tests/Fixtures/bounces/*.eml`) with
 * its placeholders filled. `{{TOKEN_UPPER}}` is derived from `TOKEN`. Shared
 * by the parser, classifier, processor, collector and end-to-end tests.
 *
 * @param  array<string, string>  $values
 */
function messagingBounceFixture(string $name, array $values): string
{
    $raw = (string) file_get_contents(__DIR__.'/Fixtures/bounces/'.$name);
    $values['TOKEN_UPPER'] = strtoupper($values['TOKEN'] ?? '');

    foreach ($values as $key => $value) {
        $raw = str_replace('{{'.$key.'}}', $value, $raw);
    }

    return $raw;
}

/**
 * The placeholder values for one delivery: its signed token, the Message-ID
 * value Konventix gave it, its address and its lower-case id.
 *
 * @return array{TOKEN: string, MESSAGE_ID: string, ADDRESS: string, ULID: string}
 */
function messagingBounceValues(string $messageId, string $address, string $fromAddress = 'noreply@sxlan.example'): array
{
    $tokens = app(VerpToken::class);

    return [
        'TOKEN' => $tokens->forMessage($messageId),
        'MESSAGE_ID' => $tokens->messageIdHeader($messageId, $fromAddress),
        'ADDRESS' => $address,
        'ULID' => strtolower($messageId),
    ];
}

/**
 * #562: a mail delivery that left the transport (`sent`), planted on a brand
 * the way the admin host needs (no ambient brand). Shared by the processor,
 * ingest, collector and end-to-end tests.
 */
function messagingSentDelivery(Brand $brand, string $address = 'erika@example.test'): MessageRecord
{
    $record = MessageRecord::factory()->sent()->make(['recipient_email' => $address]);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

/**
 * #562: an operator bounce mailbox from the environment (config), complete
 * unless an override blanks a field. Shared by the mailbox, envelope,
 * collector, console and end-to-end tests.
 *
 * @param  array<string, mixed>  $overrides  keys under `messaging.bounces`, dotted
 */
function messagingConfigureOperatorMailbox(array $overrides = []): void
{
    $values = [
        'address' => 'bounces@mail.konventix.example',
        'verp' => true,
        'imap.host' => 'imap.konventix.example',
        'imap.port' => 993,
        'imap.encryption' => 'ssl',
        'imap.username' => 'bounces',
        'imap.password' => 'environment-secret',
        'imap.folder' => 'INBOX',
        ...$overrides,
    ];

    foreach ($values as $key => $value) {
        config(['messaging.bounces.'.$key => $value]);
    }

    app()->forgetScopedInstances();
}

/**
 * A complete brand bounce configuration as stored in
 * `messaging_brand_settings.bounce`.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function messagingBrandBounce(array $overrides = []): array
{
    return [
        'address' => 'bounces@brand.example',
        'verp' => true,
        'imap_host' => 'imap.brand.example',
        'imap_port' => 993,
        'imap_encryption' => 'ssl',
        'imap_username' => 'brand-bounces',
        'imap_password' => 'brand-secret',
        'imap_folder' => 'INBOX',
        ...$overrides,
    ];
}
