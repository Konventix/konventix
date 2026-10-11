<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\ArchiveNotification;
use Konventix\Messaging\Actions\UnarchiveNotification;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\TopicAudience;
use Konventix\Messaging\Events\InboxChanged;
use Konventix\Messaging\Events\NotificationArchived;
use Konventix\Messaging\Events\NotificationRead;
use Konventix\Messaging\Inbox\InboxChangeBroadcaster;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Brands\BrandContext;

/**
 * #315: a third state. New → read → archived, in the bell and on the page.
 * Archiving implies read; unarchiving stays read; the unread count only ever
 * counts the inbox. Rows are found through the same host scope the feed lists
 * them in, so somebody else's row — or an operator notice on the brand host —
 * is a 404.
 */
function archiveOwn(object $test, array $state = []): array
{
    // withBrand() is protected on the TestCase; a global helper reaches it bound.
    $brand = (fn () => $this->withBrand())->call($test);
    $user = User::factory()->create();
    $row = InboxNotification::factory()->create([
        'brand_id' => $brand->getKey(),
        'recipient_id' => (string) $user->getKey(),
        ...$state,
    ]);

    return [$brand, $user, $row];
}

it('archives an unread notification: read and archived, with both events and one broadcast', function (): void {
    [, $user, $row] = archiveOwn($this);
    Event::fake([NotificationRead::class, NotificationArchived::class, InboxChanged::class]);

    $this->actingAs($user)->postJson("/notifications/{$row->getKey()}/archive")->assertOk();

    $row->refresh();
    expect($row->archived_at)->not->toBeNull()
        ->and($row->read_at)->not->toBeNull();
    Event::assertDispatchedTimes(NotificationRead::class, 1);
    Event::assertDispatched(NotificationArchived::class, fn (NotificationArchived $event): bool => $event->notificationId === $row->getKey()
        && $event->recipientId === (string) $user->getKey());
    Event::assertDispatched(InboxChanged::class, fn (InboxChanged $event): bool => $event->change === 'archived'
        && $event->ids === [$row->getKey()]
        && $event->broadcastAs() === 'inbox.changed'
        && $event->broadcastOn()->name === 'private-Konventix.Identity.Models.User.'.$user->getKey());
});

it('keeps the first read time when a read notification is archived, and archives once', function (): void {
    [, $user, $row] = archiveOwn($this, ['read_at' => now()->subDay()]);
    $readAt = $row->read_at;
    Event::fake([NotificationRead::class, NotificationArchived::class, InboxChanged::class]);

    $this->actingAs($user)->postJson("/notifications/{$row->getKey()}/archive")->assertOk();
    $this->travel(5)->minutes();
    $this->actingAs($user)->postJson("/notifications/{$row->getKey()}/archive")->assertOk();

    expect($row->refresh()->read_at?->equalTo($readAt))->toBeTrue();
    Event::assertNotDispatched(NotificationRead::class);
    Event::assertDispatchedTimes(NotificationArchived::class, 1);
    Event::assertDispatchedTimes(InboxChanged::class, 1);
});

it('unarchives a notification and leaves it read', function (): void {
    [, $user, $row] = archiveOwn($this, ['read_at' => now(), 'archived_at' => now()]);

    $this->actingAs($user)->deleteJson("/notifications/{$row->getKey()}/archive")->assertOk();

    $row->refresh();
    expect($row->archived_at)->toBeNull()
        ->and($row->read_at)->not->toBeNull();
    $this->actingAs($user)->getJson('/notifications/feed')
        ->assertJsonPath('unread', 0)
        ->assertJsonCount(1, 'notifications');
});

it('keeps archived notifications out of the feed, the page and the unread count', function (): void {
    [$brand, $user] = archiveOwn($this);
    InboxNotification::factory()->archived()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey()]);
    // Even an archived row that somehow stayed unread never counts.
    InboxNotification::factory()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey(), 'archived_at' => now()]);

    $this->actingAs($user)->getJson('/notifications/feed')
        ->assertOk()
        ->assertJsonPath('unread', 1)
        ->assertJsonCount(1, 'notifications')
        ->assertJsonPath('notifications.0.archivedAt', null);

    $this->actingAs($user)->get('/notifications')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('notifications/Index')
            ->where('view', 'inbox')
            ->where('unread', 1)
            ->where('archived', 2)
            ->count('notifications.data', 1));
});

it('lists the archive on its own view, newest archived first', function (): void {
    [$brand, $user, $inbox] = archiveOwn($this);
    $older = InboxNotification::factory()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey(), 'read_at' => now(), 'archived_at' => now()->subDays(2)]);
    $newer = InboxNotification::factory()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey(), 'read_at' => now(), 'archived_at' => now()->subDay()]);

    $this->actingAs($user)->get('/notifications?view=archive')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('view', 'archive')
            ->where('unread', 1)
            ->count('notifications.data', 2)
            ->where('notifications.data.0.id', $newer->getKey())
            ->where('notifications.data.1.id', $older->getKey())
            ->where('notifications.data.0.archivedAt', fn ($value) => $value !== null));
});

it('archives everything already read and nothing unread, one event per row', function (): void {
    [$brand, $user, $unread] = archiveOwn($this);
    $reads = InboxNotification::factory()->count(2)->read()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey()]);
    $foreign = InboxNotification::factory()->read()->create(['brand_id' => $brand->getKey()]);
    Event::fake([NotificationArchived::class, InboxChanged::class]);

    $this->actingAs($user)->postJson('/notifications/archive-read')->assertOk()->assertJsonPath('archived', 2);

    expect($unread->refresh()->archived_at)->toBeNull()
        ->and($reads->every(fn (InboxNotification $row): bool => $row->refresh()->archived_at !== null))->toBeTrue()
        ->and($foreign->refresh()->archived_at)->toBeNull();
    Event::assertDispatchedTimes(NotificationArchived::class, 2);
    Event::assertDispatchedTimes(InboxChanged::class, 1);
    // A bulk change names no ids: the other tabs refetch.
    Event::assertDispatched(InboxChanged::class, fn (InboxChanged $event): bool => $event->change === 'archived' && $event->ids === []);
});

it('answers the page\'s Inertia visits with a redirect back', function (): void {
    [, $user, $row] = archiveOwn($this, ['read_at' => now(), 'archived_at' => now()]);
    $other = InboxNotification::factory()->create(['brand_id' => $row->brand_id, 'recipient_id' => (string) $user->getKey(), 'read_at' => now()]);

    $this->actingAs($user)->from('/notifications')->post("/notifications/{$other->getKey()}/archive")->assertRedirect('/notifications');
    $this->actingAs($user)->from('/notifications?view=archive')->delete("/notifications/{$other->getKey()}/archive")->assertRedirect('/notifications?view=archive');
    $this->actingAs($user)->from('/notifications')->post('/notifications/archive-read')->assertRedirect('/notifications');
});

it('refuses another person\'s notification and an operator notice from the brand host', function (): void {
    [$brand, $user] = archiveOwn($this);
    $foreign = InboxNotification::factory()->create(['brand_id' => $brand->getKey()]);
    app(TopicRegistry::class)->register(new Topic(
        key: 'test.archive-operator',
        label: 'Archive operator topic',
        defaultChannels: [Channel::InApp],
        audience: TopicAudience::Operator,
    ));
    $notice = InboxNotification::factory()->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey(), 'topic_key' => 'test.archive-operator']);

    $this->actingAs($user)->postJson("/notifications/{$foreign->getKey()}/archive")->assertNotFound();
    $this->actingAs($user)->postJson("/notifications/{$notice->getKey()}/archive")->assertNotFound();
    $this->actingAs($user)->deleteJson("/notifications/{$foreign->getKey()}/archive")->assertNotFound();

    expect($foreign->refresh()->archived_at)->toBeNull()
        ->and($notice->refresh()->archived_at)->toBeNull();
});

it('sends nothing to the other tabs without a brand, as on the admin host, and never fails the archive on a failed push', function (): void {
    [, $user, $row] = archiveOwn($this, ['read_at' => now()]);
    $broadcaster = app(InboxChangeBroadcaster::class);
    Event::fake([InboxChanged::class]);

    app(BrandContext::class)->forget();
    $broadcaster->send((string) $user->getKey(), 'archived', [$row->getKey()]);
    Event::assertNotDispatched(InboxChanged::class);

    $this->withBrand();
    $broadcaster->send((string) $user->getKey(), 'archived', [$row->getKey()]);
    Event::assertDispatchedTimes(InboxChanged::class, 1);
});

it('archives nothing and pushes nothing when nothing was read', function (): void {
    [, $user] = archiveOwn($this);
    Event::fake([NotificationArchived::class, InboxChanged::class]);

    $this->actingAs($user)->postJson('/notifications/archive-read')->assertOk()->assertJsonPath('archived', 0);

    Event::assertNotDispatched(NotificationArchived::class);
    Event::assertNotDispatched(InboxChanged::class);
});

it('does not fail the archive when the push to the other tabs throws', function (): void {
    [, $user, $row] = archiveOwn($this, ['read_at' => now()]);
    Event::listen(InboxChanged::class, function (): void {
        throw new RuntimeException('Reverb is down');
    });

    $this->actingAs($user)->postJson("/notifications/{$row->getKey()}/archive")->assertOk();

    expect($row->refresh()->archived_at)->not->toBeNull();
});

it('re-reads the row under its lock: a stale copy archived twice announces once', function (): void {
    [, $user, $row] = archiveOwn($this);
    $stale = InboxNotification::withoutBrandScope()->findOrFail($row->getKey());
    Event::fake([NotificationRead::class, NotificationArchived::class, InboxChanged::class]);

    app(ArchiveNotification::class)->handle($row);
    $second = app(ArchiveNotification::class)->handle($stale);

    Event::assertDispatchedTimes(NotificationRead::class, 1);
    Event::assertDispatchedTimes(NotificationArchived::class, 1);
    Event::assertDispatchedTimes(InboxChanged::class, 1);
    expect($second->archived_at)->not->toBeNull()
        ->and($second->read_at)->not->toBeNull();
});

it('sends a page past the end back to the first page, in both views', function (): void {
    [$brand, $user] = archiveOwn($this);
    // Inbox: 1 row from archiveOwn(); asking for page 2 finds nothing.
    $this->actingAs($user)->get('/notifications?page=2')->assertRedirect('/notifications');
    $this->actingAs($user)->get('/notifications?view=archive&page=3')->assertRedirect('/notifications?view=archive');

    // The empty first page is not a redirect loop.
    InboxNotification::withoutBrandScope()->where('recipient_id', (string) $user->getKey())->delete();
    $this->actingAs($user)->get('/notifications')->assertOk();
    $this->actingAs($user)->get('/notifications?page=1')->assertOk();

    // A page that still holds rows is served as it is.
    InboxNotification::factory()->count(26)->create(['brand_id' => $brand->getKey(), 'recipient_id' => (string) $user->getKey()]);
    $this->actingAs($user)->get('/notifications?page=2')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->count('notifications.data', 1)->where('notifications.current_page', 2));
});

it('restores from the committed row under a lock, not from a stale copy', function (): void {
    [, , $row] = archiveOwn($this, ['read_at' => now(), 'archived_at' => now()]);
    $stale = InboxNotification::withoutBrandScope()->findOrFail($row->getKey());
    // A second tab restored it between this caller's read and its write.
    InboxNotification::withoutBrandScope()->whereKey($row->getKey())->update(['archived_at' => null]);
    Event::fake([InboxChanged::class]);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(UnarchiveNotification::class)->handle($stale);

    Event::assertNotDispatched(InboxChanged::class);
    expect(collect($statements)->contains(fn (string $sql): bool => str_contains(strtolower($sql), 'for update')))->toBeTrue();
});
