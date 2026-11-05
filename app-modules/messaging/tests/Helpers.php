<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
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
use Konventix\Messaging\Contracts\NoticeSubject;
use Konventix\Messaging\Contracts\NoticeSummary;
use Konventix\Messaging\Data\ArrayPayloadData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Enums\TopicAudience;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Messaging\Models\OnCallSlot;
use Konventix\Messaging\Notices\DefaultNoticeStage;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\NoticeSubjectRef;
use Konventix\Messaging\Notices\NoticeSummaryEntry;
use Konventix\Messaging\Notices\NoticeSummaryInput;
use Konventix\Messaging\Notices\NoticeType;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Notices\RaisedNotice;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Permissions\PermissionHolders;
use Spatie\LaravelData\Data;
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

/*
|--------------------------------------------------------------------------
| Notice chains (#649 AP3)
|--------------------------------------------------------------------------
|
| A notice type of a pretend module, with a subject whose viewers are real
| capability holders (like Support's `RequestViewers`): on a brand, the
| holders of `messaging.view-message-log` on that brand; for a notice without
| a brand, the operator's console users (`platform.access-admin`). Its own
| reaction and its payload are switched per test through static state that
| `messagingNoticeFixtures()` resets.
|
*/

final class MessagingTestNoticeSubject implements NoticeSubject
{
    public const string VIEW_PERMISSION = 'messaging.view-message-log';

    /** @var array<string, true> */
    public static array $reacted = [];

    public static bool $payloadFails = false;

    public static ?string $payloadTitle = null;

    public function __construct(private readonly PermissionHolders $holders) {}

    public function viewers(string $operatorId, ?string $brandId): array
    {
        return $brandId === null
            ? $this->holders->userIdsWithPermission($operatorId, 'platform.access-admin')
            : $this->holders->userIdsWithPermission($brandId, self::VIEW_PERMISSION);
    }

    public function hasReaction(NoticeSubjectRef $subject): bool
    {
        return isset(self::$reacted[$subject->subjectId]);
    }

    public function payload(NoticeSubjectRef $subject): ?Data
    {
        if (self::$payloadFails) {
            throw new RuntimeException('payload down');
        }

        return self::$payloadTitle === null ? null : new ArrayPayloadData([
            ...$subject->payload,
            'title' => self::$payloadTitle,
        ]);
    }
}

/**
 * A subject of the pretend module whose payload can never be built: the
 * stage rolls back every time, which is what the tick's failure path needs.
 */
final class MessagingTestBrokenNoticeSubject implements NoticeSubject
{
    public function viewers(string $operatorId, ?string $brandId): array
    {
        return [];
    }

    public function hasReaction(NoticeSubjectRef $subject): bool
    {
        return false;
    }

    public function payload(NoticeSubjectRef $subject): ?Data
    {
        throw new RuntimeException('broken subject');
    }
}

/**
 * A summary builder of the pretend module: says how many, and answers null
 * (nothing to report) when every entry's payload says `quiet`.
 */
final class MessagingTestNoticeSummary implements NoticeSummary
{
    public function templateKey(): string
    {
        return 'messaging-test.incident-summary';
    }

    public function payload(NoticeSummaryInput $input): ?Data
    {
        $loud = array_filter($input->entries, fn (NoticeSummaryEntry $entry): bool => ($entry->payload['quiet'] ?? false) !== true);

        return $loud === [] ? null : new ArrayPayloadData([
            'count' => count($loud),
            'until' => $input->until->toIso8601String(),
            'timezone' => $input->timezone,
        ]);
    }
}

/**
 * Registers the pretend module's notice types, topic and templates, and
 * resets the subject's switches. Called from `beforeEach()`; the registries
 * are rebuilt with the application for every test.
 *
 * - `messaging-test.incident`: D-ESC-08's shape — stage 1 the operator's
 *   admins at once, stage 2 the brand's viewers after 240 minutes with the
 *   night pause, for brand notices only;
 * - `messaging-test.digest`: a daily summary with its own builder;
 * - `messaging-test.plain-digest`: a daily summary with the generic one.
 */
function messagingNoticeFixtures(): void
{
    MessagingTestNoticeSubject::$reacted = [];
    MessagingTestNoticeSubject::$payloadFails = false;
    MessagingTestNoticeSubject::$payloadTitle = null;

    app(TopicRegistry::class)->register(new Topic(
        key: 'messaging-test.incidents',
        label: 'Test incidents',
        defaultChannels: [Channel::InApp, Channel::Mail],
        audience: TopicAudience::Operator,
    ));

    $templates = app(TemplateRegistry::class);

    foreach (['messaging-test.incident-notice' => '{{ $title }}', 'messaging-test.incident-summary' => '{{ $count }} incidents'] as $key => $subject) {
        $templates->register(new MessageTemplate(
            key: $key,
            subjects: ['en' => $subject, 'de' => $subject],
            bodies: ['en' => '<p>'.$subject.'</p>', 'de' => '<p>'.$subject.'</p>'],
            defaultLocale: 'en',
        ));
    }

    $types = app(NoticeTypeRegistry::class);
    $types->registerSubject('messaging-test.thing', MessagingTestNoticeSubject::class);

    $types->register(new NoticeType(
        key: 'messaging-test.incident',
        label: 'Test incident',
        topicKey: 'messaging-test.incidents',
        templateKey: 'messaging-test.incident-notice',
        subjectType: 'messaging-test.thing',
        defaultChain: [
            new DefaultNoticeStage(operatorAdmins: true),
            new DefaultNoticeStage(
                delayMinutes: 240,
                pauseAtNight: true,
                permissions: [MessagingTestNoticeSubject::VIEW_PERMISSION],
                brandOnly: true,
            ),
        ],
    ));

    $types->register(new NoticeType(
        key: 'messaging-test.digest',
        label: 'Test digest',
        topicKey: 'messaging-test.incidents',
        templateKey: 'messaging-test.incident-notice',
        subjectType: 'messaging-test.thing',
        defaultDelivery: NoticeDelivery::DailySummary,
        defaultChain: [new DefaultNoticeStage(operatorAdmins: true)],
        summary: MessagingTestNoticeSummary::class,
    ));

    $types->register(new NoticeType(
        key: 'messaging-test.plain-digest',
        label: 'Plain digest',
        topicKey: 'messaging-test.incidents',
        templateKey: 'messaging-test.incident-notice',
        subjectType: 'messaging-test.thing',
        defaultDelivery: NoticeDelivery::DailySummary,
        defaultChain: [new DefaultNoticeStage(operatorAdmins: true)],
    ));
}

/**
 * Somebody holding these capabilities on one team (a brand, or the operator
 * for console capabilities), with a recipient row Messaging can address.
 *
 * @param  list<string>  $permissions
 */
function messagingNoticeHolder(string $teamId, array $permissions, string $roleName): User
{
    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web', 'brand_id' => $teamId]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();

    event(new UserRegistered(
        userId: (string) $user->getKey(),
        brandId: $teamId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $teamId,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user;
}

/**
 * A brand desk that can see the pretend module's subjects on that brand.
 */
function messagingNoticeDesk(string $brandId, string $roleName = 'Notice desk'): User
{
    return messagingNoticeHolder($brandId, [MessagingTestNoticeSubject::VIEW_PERMISSION], $roleName);
}

/**
 * A console user of the operator (`platform.access-admin`), who can see
 * notices without a brand and is stage 1 of the default chain.
 */
function messagingNoticeAdmin(string $operatorId, string $roleName = 'Notice admin'): User
{
    return messagingNoticeHolder($operatorId, ['platform.access-admin'], $roleName);
}

/**
 * A configured chain stage with its targets.
 *
 * @param  list<string>  $userIds
 * @param  list<string>  $groupIds
 * @param  list<string>  $roleKeys
 * @param  list<string>|null  $brandIds
 */
function messagingChainStage(
    string $operatorId,
    int $position,
    array $userIds = [],
    ?int $delay = null,
    ?bool $pause = null,
    array $groupIds = [],
    array $roleKeys = [],
    ?array $brandIds = null,
    bool $onCall = false,
    string $type = 'messaging-test.incident',
): ChainStage {
    $stage = ChainStage::query()->create([
        'operator_id' => $operatorId,
        'notice_type' => $type,
        'position' => $position,
        'delay_minutes' => $delay ?? ($position === 1 ? 0 : 30),
        'pause_at_night' => $pause ?? $position !== 1,
        'brand_ids' => $brandIds,
        'includes_on_call' => $onCall,
    ]);

    foreach (array_values(array_unique($userIds)) as $userId) {
        DB::table('messaging_chain_stage_members')->insert(['stage_id' => $stage->getKey(), 'user_id' => $userId]);
    }

    foreach (array_values(array_unique($groupIds)) as $groupId) {
        DB::table('messaging_chain_stage_groups')->insert(['stage_id' => $stage->getKey(), 'group_id' => $groupId]);
    }

    foreach (array_values(array_unique($roleKeys)) as $roleKey) {
        DB::table('messaging_chain_stage_roles')->insert(['stage_id' => $stage->getKey(), 'role_key' => $roleKey]);
    }

    return $stage;
}

/**
 * A notice group with its members.
 *
 * @param  list<string>  $userIds
 */
function messagingNoticeGroup(string $operatorId, string $name, array $userIds = []): NoticeGroup
{
    $group = NoticeGroup::query()->create(['operator_id' => $operatorId, 'name' => $name]);

    foreach (array_values(array_unique($userIds)) as $userId) {
        DB::table('messaging_notice_group_members')->insert(['group_id' => $group->getKey(), 'user_id' => $userId]);
    }

    return $group;
}

/**
 * Raises a notice of the pretend module as its listener would: dispatched as
 * the module's system actor.
 *
 * @param  array<string, mixed>  $payload
 */
function messagingRaiseNotice(
    ?string $brandId,
    string $subjectId = 'thing-1',
    string $type = 'messaging-test.incident',
    ?string $dedupeKey = null,
    array $payload = [],
    ?string $operatorId = null,
): RaisedNotice {
    return app(ActionDispatcher::class)->as(Actor::system('messaging:test'))->dispatch(
        RaiseNotice::class,
        new NoticeRequest(
            typeKey: $type,
            brandId: $brandId,
            subjectType: 'messaging-test.thing',
            subjectId: $subjectId,
            dedupeKey: $dedupeKey ?? $type.':'.$subjectId,
            payload: new ArrayPayloadData(['title' => 'Incident '.$subjectId, 'url' => 'https://admin.example.test/things/'.$subjectId, ...$payload]),
            operatorId: $operatorId,
        ),
    );
}

/**
 * The recipients of the queued sends of one template, under `Queue::fake()`.
 *
 * @return list<string>
 */
function messagingNoticeRecipients(string $templateKey = 'messaging-test.incident-notice'): array
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    )->pluck('message.recipientId')->unique()->values()->all();
}

/**
 * The queued envelopes of one template, under `Queue::fake()`.
 *
 * @return Collection<int, SendMessageData>
 */
function messagingNoticeEnvelopes(string $templateKey = 'messaging-test.incident-notice'): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    )->map(fn (SendQueuedMessage $job): SendMessageData => $job->message)->values();
}

/**
 * Gives a brand its Messaging timezone (night pause and the 08:00 summary).
 */
function messagingNoticeTimezone(string $brandId, string $timezone): void
{
    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brandId)->first() ?? new BrandMailSettings;
    $settings->forceFill([
        'brand_id' => $brandId,
        'from_name' => $settings->from_name ?? 'Notice test',
        'from_address' => $settings->from_address ?? 'notices@example.test',
        'timezone' => $timezone,
    ])->save();
}

/** A weekly slot of the operator (ISO weekday, wall-clock times). */
function onCallStore(string $operatorId, int $weekday, string $start, string $end, string $userId): OnCallSlot
{
    return OnCallSlot::query()->create(['operator_id' => $operatorId, 'weekday' => $weekday, 'starts_at_time' => $start, 'ends_at_time' => $end, 'user_id' => $userId]);
}

function onCallOverride(string $operatorId, string $from, string $until, ?string $userId, ?string $note = null): OnCallOverride
{
    return OnCallOverride::query()->create([
        'operator_id' => $operatorId,
        'starts_at' => CarbonImmutable::parse($from, 'UTC'),
        'ends_at' => CarbonImmutable::parse($until, 'UTC'),
        'user_id' => $userId,
        'note' => $note,
    ]);
}

/** Words a response must never carry: planted in the places a secret or a mail text could leak from. */
const MESSAGING_API_SECRETS = ['SECRET-SUBJECT', 'SECRET-BODY', 'SECRET-PAYLOAD', 'SECRET-PROVIDER-ID', 'SECRET-ATTACHMENT', 'SECRET-SMTP-PASSWORD', 'SECRET-OVERRIDE-BLADE'];

/**
 * A delivery with a mail text, a payload, an attachment and a provider id on it:
 * everything the API must leave out.
 *
 * @param  array<string, mixed>  $attributes
 */
function messagingApiMessage(Brand $brand, array $attributes = []): MessageRecord
{
    return messagingLogRow($brand, [
        'recipient_email' => 'erika@example.test',
        'template_key' => 'registration.confirmed',
        'status' => MessageStatus::Sent,
        'sent_at' => now(),
        'rendered_subject' => 'SECRET-SUBJECT',
        'rendered_body' => 'SECRET-BODY',
        'payload' => ['token' => 'SECRET-PAYLOAD'],
        'provider_message_id' => 'SECRET-PROVIDER-ID',
        'attachments' => [['path' => '/srv/SECRET-ATTACHMENT.pdf', 'as' => 'SECRET-ATTACHMENT.pdf']],
        ...$attributes,
    ]);
}

function messagingApiAssertNoSecrets(string $json): void
{
    foreach (MESSAGING_API_SECRETS as $secret) {
        expect($json)->not->toContain($secret);
    }

    foreach (['renderedSubject', 'renderedBody', 'rendered_body', 'payload', 'attachments', 'providerMessageId', 'password', 'transport', 'smtp', 'imap', 'token', 'signed'] as $field) {
        expect($json)->not->toContain('"'.$field.'"');
    }
}
