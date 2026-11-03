<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\ArchiveNotification;
use Konventix\Messaging\Actions\ArchiveReadNotifications;
use Konventix\Messaging\Actions\FlushHeldMessages;
use Konventix\Messaging\Actions\MarkAllNotificationsRead;
use Konventix\Messaging\Actions\MarkNotificationRead;
use Konventix\Messaging\Actions\RegisterPushSubscription;
use Konventix\Messaging\Actions\RemovePushSubscription;
use Konventix\Messaging\Actions\UnarchiveNotification;
use Konventix\Messaging\Actions\UpdateNotificationPreferences;
use Konventix\Messaging\Data\PushSubscriptionData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Events\InboxChanged;
use Konventix\Messaging\Events\NotificationArchived;
use Konventix\Messaging\Events\NotificationRead;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Queries\InboxQuery;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\NoticeChainSettingsQuery;
use Konventix\Messaging\Queries\NotificationPreferencesQuery;
use Konventix\Messaging\Queries\OnCallRosterQuery;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Messaging\Queries\TemplateOverridesQuery;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

/**
 * ADR-0015 for Messaging's participant surfaces, its one system path and its
 * navigation (addendum §3, step 1 of 0.27.0): per Action an allow and a
 * denial, per participant Query a foreign row that is absent (404 over HTTP),
 * per navigation entry visible with and hidden without its Query's
 * capability, and the sweep's named actor. The behaviour itself stays pinned
 * by NotificationArchiveTest, InAppInboxTest, NotificationPreferencesPageTest
 * and PushChannelTest.
 *
 * Helper names are prefixed `messagingOwn`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function messagingOwnRow(Brand $brand, User $user, array $state = []): InboxNotification
{
    return InboxNotification::factory()->create([
        'brand_id' => $brand->getKey(),
        'recipient_id' => (string) $user->getKey(),
        ...$state,
    ]);
}

function messagingOwnTopic(): void
{
    app(TopicRegistry::class)->register(new Topic(
        key: 'test.own-news',
        label: 'News and updates',
        defaultChannels: [Channel::Mail, Channel::InApp],
    ));
    app(TopicRegistry::class)->register(new Topic(
        key: 'test.own-security',
        label: 'Security notices',
        defaultChannels: [Channel::Mail],
        suppressible: false,
    ));
}

function messagingOwnPush(string $endpoint = 'https://push.example.test/send/own'): PushSubscriptionData
{
    return new PushSubscriptionData(
        endpoint: $endpoint,
        p256dh: base64_encode(random_bytes(65)),
        auth: base64_encode(random_bytes(16)),
    );
}

// ---------------------------------------------------------------------------
// Denials: one per Action, audited and logged, nothing written
// ---------------------------------------------------------------------------

it('refuses the five inbox Actions on another person\'s notifications, audited', function (): void {
    $brand = $this->withBrand();
    $owner = User::factory()->create();
    $row = messagingOwnRow($brand, $owner);
    $read = messagingOwnRow($brand, $owner, ['read_at' => now()]);
    $archived = messagingOwnRow($brand, $owner, ['read_at' => now(), 'archived_at' => now()]);

    messagingAssertDenied(MarkNotificationRead::class, $row);
    messagingAssertDenied(ArchiveNotification::class, $row);
    messagingAssertDenied(UnarchiveNotification::class, $archived);
    messagingAssertDenied(MarkAllNotificationsRead::class, (string) $owner->getKey());
    messagingAssertDenied(ArchiveReadNotifications::class, (string) $owner->getKey());

    expect($row->refresh()->read_at)->toBeNull()
        ->and($row->archived_at)->toBeNull()
        ->and($read->refresh()->archived_at)->toBeNull()
        ->and($archived->refresh()->archived_at)->not->toBeNull();
});

it('refuses UpdateNotificationPreferences, RegisterPushSubscription and RemovePushSubscription for another person, audited', function (): void {
    $this->withBrand();
    messagingOwnTopic();
    $owner = User::factory()->create();
    $subscription = PushSubscription::factory()->create(['recipient_id' => (string) $owner->getKey()]);

    messagingAssertDenied(UpdateNotificationPreferences::class, (string) $owner->getKey(), [['topic' => 'test.own-news', 'channel' => 'mail', 'enabled' => false]]);
    messagingAssertDenied(RegisterPushSubscription::class, (string) $owner->getKey(), messagingOwnPush(), 'localhost', null, null);
    messagingAssertDenied(RemovePushSubscription::class, (string) $owner->getKey(), $subscription->endpoint);

    expect(NotificationPreference::query()->count())->toBe(0)
        ->and(PushSubscription::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Allows: the dispatcher as the recipient
// ---------------------------------------------------------------------------

it('lets a person read, archive and restore their own notifications', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);
    Event::fake([NotificationRead::class, NotificationArchived::class, InboxChanged::class]);
    $dispatcher = app(ActionDispatcher::class);

    $row = messagingOwnRow($brand, $user);
    $dispatcher->dispatch(MarkNotificationRead::class, $row);
    expect($row->refresh()->read_at)->not->toBeNull();

    $archive = messagingOwnRow($brand, $user);
    $dispatcher->dispatch(ArchiveNotification::class, $archive);
    expect($archive->refresh()->archived_at)->not->toBeNull();

    $dispatcher->dispatch(UnarchiveNotification::class, $archive);
    expect($archive->refresh()->archived_at)->toBeNull();
});

it('lets a person mark all and archive the read ones of their own inbox', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);
    Event::fake([NotificationRead::class, NotificationArchived::class, InboxChanged::class]);
    messagingOwnRow($brand, $user);
    messagingOwnRow($brand, $user);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->dispatch(MarkAllNotificationsRead::class, (string) $user->getKey()))->toBe(2)
        ->and($dispatcher->dispatch(ArchiveReadNotifications::class, (string) $user->getKey()))->toBe(2);
});

it('lets a person update their own preferences, ignoring unknown and non-suppressible topics', function (): void {
    $this->withBrand();
    messagingOwnTopic();
    $user = User::factory()->create();
    $this->actingAs($user);

    $written = app(ActionDispatcher::class)->dispatch(UpdateNotificationPreferences::class, (string) $user->getKey(), [
        ['topic' => 'test.own-news', 'channel' => 'mail', 'enabled' => false],
        ['topic' => 'test.own-security', 'channel' => 'mail', 'enabled' => false],
        ['topic' => 'test.unknown', 'channel' => 'mail', 'enabled' => false],
    ]);

    expect($written)->toBe(1);

    $row = NotificationPreference::query()->sole();

    expect($row->recipient_id)->toBe((string) $user->getKey())
        ->and($row->topic_key)->toBe('test.own-news')
        ->and($row->channel)->toBe(Channel::Mail)
        ->and($row->enabled)->toBeFalse();
});

it('lets a person register a device once per endpoint and remove it', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(RegisterPushSubscription::class, (string) $user->getKey(), messagingOwnPush(), 'localhost', null, 'device-hash');
    $again = messagingOwnPush();
    $dispatcher->dispatch(RegisterPushSubscription::class, (string) $user->getKey(), $again, 'localhost', null, 'device-hash');

    $rows = PushSubscription::query()->where('recipient_id', (string) $user->getKey())->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->p256dh)->toBe($again->p256dh)
        ->and($rows[0]->host)->toBe('localhost')
        ->and($rows[0]->device_key)->toBe('device-hash');

    expect($dispatcher->dispatch(RemovePushSubscription::class, (string) $user->getKey(), $again->endpoint))->toBe(1)
        ->and(PushSubscription::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Participant Queries: someone else's row is absent
// ---------------------------------------------------------------------------

it('answers 404 for another person\'s notification on read, archive and restore, and changes nothing', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    $row = messagingOwnRow($brand, User::factory()->create());

    $this->actingAs($me)->postJson("/notifications/{$row->getKey()}/read")->assertNotFound();
    $this->actingAs($me)->postJson("/notifications/{$row->getKey()}/archive")->assertNotFound();
    $this->actingAs($me)->deleteJson("/notifications/{$row->getKey()}/archive")->assertNotFound();

    expect($row->refresh()->read_at)->toBeNull()
        ->and($row->archived_at)->toBeNull();
});

it('reads only the actor\'s own rows through InboxQuery, in the view asked for', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    $other = User::factory()->create();
    $inbox = messagingOwnRow($brand, $me);
    $archived = messagingOwnRow($brand, $me, ['read_at' => now(), 'archived_at' => now()]);
    messagingOwnRow($brand, $other);
    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(InboxQuery::class)->pluck('id')->all())->toBe([$inbox->getKey()])
        ->and($dispatcher->query(InboxQuery::class, InboxQuery::ARCHIVE)->pluck('id')->all())->toBe([$archived->getKey()])
        ->and($dispatcher->query(InboxQuery::class, InboxQuery::ALL)->pluck('id')->sort()->values()->all())->toBe(collect([$inbox->getKey(), $archived->getKey()])->sort()->values()->all());
});

it('reads no inbox and no preferences for an actor that is not a person', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    messagingOwnRow($brand, $user);
    NotificationPreference::query()->create(['recipient_id' => (string) $user->getKey(), 'topic_key' => 'x', 'channel' => 'mail', 'enabled' => false]);

    $system = app(ActionDispatcher::class)->as(Actor::system('messaging:test'));

    expect($system->query(InboxQuery::class)->count())->toBe(0)
        ->and($system->query(NotificationPreferencesQuery::class)->count())->toBe(0);
});

it('lists only the actor\'s own preference rows through NotificationPreferencesQuery', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $other = User::factory()->create();
    NotificationPreference::query()->create(['recipient_id' => (string) $me->getKey(), 'topic_key' => 'mine', 'channel' => 'mail', 'enabled' => false]);
    NotificationPreference::query()->create(['recipient_id' => (string) $other->getKey(), 'topic_key' => 'theirs', 'channel' => 'mail', 'enabled' => false]);
    $this->actingAs($me);

    expect(app(ActionDispatcher::class)->query(NotificationPreferencesQuery::class)->pluck('topic_key')->all())->toBe(['mine']);
});

// ---------------------------------------------------------------------------
// System path: the flush sweep is the system's alone
// ---------------------------------------------------------------------------

it('refuses FlushHeldMessages to a person without the capability, audited', function (): void {
    $brand = $this->withBrand();
    $held = messagingLogRow($brand, ['status' => MessageStatus::Held, 'hold_until' => now()->subMinute(), 'channel' => Channel::Mail]);

    messagingAssertDenied(FlushHeldMessages::class);

    expect($held->refresh()->status)->toBe(MessageStatus::Held);
});

it('lets only the system run the flush sweep, even for a person holding its capability', function (): void {
    $operator = instanceOperator();
    $brand = Brand::factory()->for($operator)->create();
    // The sweep renders what it releases; the factory's template key needs a template.
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'test.template',
        subjects: ['en' => 'Held'],
        bodies: ['en' => 'Held body'],
    ));
    $held = messagingLogRow($brand, ['status' => MessageStatus::Held, 'hold_until' => now()->subMinute(), 'channel' => Channel::Mail]);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity']);
    messagingConsoleSignIn($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(FlushHeldMessages::class))->toThrow(AuthorizationDenied::class)
        ->and($held->refresh()->status)->toBe(MessageStatus::Held);

    $result = app(ActionDispatcher::class)->as(Actor::system('messaging:flush-held'))->dispatch(FlushHeldMessages::class);

    expect($result)->toHaveKeys(['flushed', 'digests', 'reheld']);
});

it('dispatches the scheduled sweep under the actor name messaging:flush-held', function (): void {
    $source = file_get_contents(base_path('app-modules/messaging/src/Console/FlushHeldMessagesCommand.php'));

    expect($source)->toContain("Actor::system('messaging:flush-held')")
        ->and($source)->not->toContain('->handle(');

    $this->artisan('messaging:flush-held')->assertSuccessful();
});

// ---------------------------------------------------------------------------
// Navigation: visible with the Query's capability, hidden without
// ---------------------------------------------------------------------------

/**
 * The Messaging console entries one person sees, in display order.
 *
 * @return list<string>
 */
function messagingOwnNavLabels(Operator $operator, User $user): array
{
    messagingConsoleSignIn($operator, $user);

    return array_values(app(NavigationRegistry::class)
        ->visible(NavigationItem::AREA_ADMIN)
        ->pluck('label')
        ->intersect(['Mail settings', 'Messages', 'Message templates'])
        ->values()
        ->all());
}

it('names a Query on each Messaging console entry instead of a permission', function (): void {
    $items = app(NavigationRegistry::class)->all()->where('module', 'messaging');

    expect($items->pluck('query', 'label')->all())->toBe([
        'Mail settings' => MailSettingsQuery::class,
        'Messages' => MessageLogQuery::class,
        'Message templates' => TemplateOverridesQuery::class,
        'Suppression list' => SuppressionsQuery::class,
        'Notification chains' => NoticeChainSettingsQuery::class,
        'On call' => OnCallRosterQuery::class,
        'On call' => OnCallRosterQuery::class,
    ]);
});

it('shows each Messaging console entry only to a person who holds its Query\'s capability', function (): void {
    $operator = instanceOperator();

    $all = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-sender-identity', 'messaging.view-message-log', 'messaging.manage-message-templates']);
    $logOnly = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);
    $none = messagingConsoleUser($operator, ['platform.access-admin']);

    expect(messagingOwnNavLabels($operator, $all))->toBe(['Mail settings', 'Messages', 'Message templates'])
        ->and(messagingOwnNavLabels($operator, $logOnly))->toBe(['Messages'])
        ->and(messagingOwnNavLabels($operator, $none))->toBe([]);
});
