<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Bounces\BounceInboxUnavailable;
use Konventix\Messaging\Bounces\BounceMailbox;
use Konventix\Messaging\Bounces\InboxMessage;
use Konventix\Messaging\Bounces\VerpToken;
use Konventix\Messaging\Contracts\BounceInbox;
use Konventix\Messaging\Contracts\BounceInboxFactory;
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

/**
 * #562 §13: an in-memory IMAP server for the bounce tests. One inbox per
 * mailbox key; folders hold [uid => [raw, size, internalDate]]; it records
 * opens (with the read-only flag), folder creations, moves and closes, and
 * can be told to fail an open with a reason or a move. Bound for
 * `BounceInboxFactory` by `messagingFakeInbox()`.
 */
final class MessagingFakeBounceInboxFactory implements BounceInboxFactory
{
    /** @var array<string, MessagingFakeBounceInbox> */
    public array $inboxes = [];

    /** @var array<string, string> mailbox key => BounceInboxUnavailable reason */
    public array $failures = [];

    /** @var list<array{key: string, readOnly: bool}> */
    public array $opens = [];

    public function inbox(BounceMailbox|string $mailbox): MessagingFakeBounceInbox
    {
        $key = $mailbox instanceof BounceMailbox ? $mailbox->key : $mailbox;

        return $this->inboxes[$key] ??= new MessagingFakeBounceInbox;
    }

    public function failOpen(BounceMailbox|string $mailbox, string $reason): void
    {
        $this->failures[$mailbox instanceof BounceMailbox ? $mailbox->key : $mailbox] = $reason;
    }

    public function open(BounceMailbox $mailbox, bool $readOnly = false): BounceInbox
    {
        $this->opens[] = ['key' => $mailbox->key, 'readOnly' => $readOnly];

        if (isset($this->failures[$mailbox->key])) {
            throw new BounceInboxUnavailable($this->failures[$mailbox->key]);
        }

        $inbox = $this->inbox($mailbox);

        if (! isset($inbox->folders[$mailbox->folder])) {
            throw new BounceInboxUnavailable('folder');
        }

        $inbox->folder = $mailbox->folder;
        $inbox->readOnly = $readOnly;
        $inbox->closed = false;

        return $inbox;
    }
}

final class MessagingFakeBounceInbox implements BounceInbox
{
    /** @var array<string, array<int, array{raw: string, size: int, internalDate: ?CarbonImmutable}>> */
    public array $folders = ['INBOX' => []];

    public string $folder = 'INBOX';

    public bool $readOnly = false;

    public bool $closed = false;

    /** @var list<string> */
    public array $created = [];

    /** @var list<array{uid: int, folder: string}> */
    public array $moves = [];

    public ?string $failMovesWith = null;

    /** Runs before each raw() — a test moves the clock here. */
    public ?Closure $onRaw = null;

    private int $nextUid = 1;

    public function deliver(string $raw, ?int $size = null, ?CarbonImmutable $internalDate = null, string $folder = 'INBOX'): int
    {
        $uid = $this->nextUid++;
        $this->folders[$folder][$uid] = ['raw' => $raw, 'size' => $size ?? strlen($raw), 'internalDate' => $internalDate];

        return $uid;
    }

    /** @return list<int> */
    public function uidsIn(string $folder): array
    {
        return array_keys($this->folders[$folder] ?? []);
    }

    public function ensureFolders(array $folders): void
    {
        foreach ($folders as $name) {
            if (! isset($this->folders[$name])) {
                $this->folders[$name] = [];
                $this->created[] = $name;
            }
        }
    }

    public function messages(int $limit): array
    {
        $messages = [];

        foreach (array_slice($this->folders[$this->folder] ?? [], 0, $limit, true) as $uid => $message) {
            $messages[] = new InboxMessage($uid, $message['size'], $message['internalDate']);
        }

        return $messages;
    }

    public function raw(InboxMessage $message): string
    {
        if ($this->onRaw !== null) {
            ($this->onRaw)($message);
        }

        return $this->folders[$this->folder][$message->uid]['raw'] ?? throw new BounceInboxUnavailable('other');
    }

    public function move(InboxMessage $message, string $folder): void
    {
        if ($this->failMovesWith !== null) {
            throw new BounceInboxUnavailable($this->failMovesWith);
        }

        if ($this->readOnly || ! isset($this->folders[$folder], $this->folders[$this->folder][$message->uid])) {
            throw new BounceInboxUnavailable('move');
        }

        $this->folders[$folder][$message->uid] = $this->folders[$this->folder][$message->uid];
        unset($this->folders[$this->folder][$message->uid]);
        $this->moves[] = ['uid' => $message->uid, 'folder' => $folder];
    }

    public function count(): int
    {
        return count($this->folders[$this->folder] ?? []);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

function messagingFakeInbox(): MessagingFakeBounceInboxFactory
{
    $factory = new MessagingFakeBounceInboxFactory;
    app()->instance(BounceInboxFactory::class, $factory);

    return $factory;
}
