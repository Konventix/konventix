<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Content\Actions\CreateEntry;
use Konventix\Content\Actions\ModerateComment;
use Konventix\Content\Actions\PostComment;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\PublishScheduledEntries;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Actions\UpdateEntry;
use Konventix\Content\Blocks\Types\LatestNewsBlock;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\Audience;
use Konventix\Content\Enums\CommentState;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Events\CommentModerated;
use Konventix\Content\Events\CommentPosted;
use Konventix\Content\Events\ContentEntryPublished;
use Konventix\Content\Models\ContentComment;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Blocks\BlockRegistry;

use function Pest\Laravel\travelTo;

/**
 * Publishing, announcements (D-CNT-08) and comments (D-BATCH-7).
 * Helper names prefixed — Pest helpers are process-global (.ai/rules/tests.md).
 */
it('publishes an entry and emits the contract event', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->create();

    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);

    $published = app(PublishEntry::class)->handle($entry);

    expect($published->state)->toBe(PublicationState::Published)
        ->and($published->isLive())->toBeTrue();

    Event::assertDispatched(ContentEntryPublished::class);
    // A news entry is not an announcement; nobody should be notified.
    Event::assertNotDispatched(AnnouncementPublished::class);
});

it('emits both events for an announcement, because it is still an entry', function (): void {
    // D-CNT-08: Content declares intent, Messaging maps it to channels.
    $this->withBrand();

    $entry = ContentEntry::factory()->announcement(Urgency::Urgent)->create();

    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);

    app(PublishEntry::class)->handle($entry);

    Event::assertDispatched(ContentEntryPublished::class);
    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->urgency === 'urgent' && $e->audience === 'everyone',
    );
});

it('carries intent only, never a channel or a delivery time', function (): void {
    // D-CNT-08 gives Messaging sole authority over *how* an announcement is
    // delivered; Content deciding that would make the same announcement mean
    // different things in different modules. Checked by reflecting over the
    // payload rather than scanning the file, so the docblock explaining the
    // rule cannot trip the test that enforces it.
    $properties = array_map(
        fn (ReflectionProperty $p): string => $p->getName(),
        (new ReflectionClass(AnnouncementPublished::class))->getProperties(ReflectionProperty::IS_PUBLIC),
    );

    // `body` is content, not delivery: it is the entry's own plain text, sent
    // along only when the editor asked for the full text to travel with the
    // notification (#354). Which channel carries it, and when, is still
    // Messaging's to decide. `notificationAudience` (#25, #102) names a set of
    // people by intent — all members, the event's registrants, its ticket
    // holders — which Messaging resolves; it is still not a channel.
    expect($properties)->toEqualCanonicalizing([
        'entryId', 'brandId', 'eventId', 'slug', 'title', 'urgency', 'audience', 'publishedAt', 'body',
        'notificationAudience',
    ]);
});

it('carries the notification audience and the event on the announcement', function (): void {
    // #25, #102: `admitted` is relative to the entry's event, so the event
    // must travel beside it. A default announcement keeps the pre-#102 value.
    $this->withBrand();

    $eventId = '01JEVENTAAAA0000000000000A';

    $narrowed = ContentEntry::factory()->announcement()
        ->notificationAudience(NotificationAudience::Admitted)
        ->create(['event_id' => $eventId]);
    $default = ContentEntry::factory()->announcement()->create();

    Event::fake([AnnouncementPublished::class]);

    app(PublishEntry::class)->handle($narrowed);
    app(PublishEntry::class)->handle($default);

    Event::assertDispatchedTimes(AnnouncementPublished::class, 2);
    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->entryId === $narrowed->id
            && $e->notificationAudience === 'admitted'
            && $e->eventId === $eventId,
    );
    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->entryId === $default->id && $e->notificationAudience === 'members',
    );
});

it('stores members as the notification audience of an entry that is not an announcement', function (): void {
    // Like `urgency` and `mailFullText`: an intent nobody will read is not
    // stored; the column holds its neutral value instead.
    $brand = $this->withBrand();

    $entry = app(CreateEntry::class)->handle($brand->id, new ContentEntryData(
        type: ContentType::News,
        title: 'Plain news',
        slug: 'plain-news-audience',
        audience: Audience::Everyone,
        commentsEnabled: false,
        notificationAudience: NotificationAudience::Registered,
    ));

    expect($entry->refresh()->notification_audience)->toBe(NotificationAudience::Members);
});

it('refuses an event-bound notification audience on an announcement without an event', function (): void {
    // There is no brand-level "current event" to fall back to, so saving
    // `registered`/`admitted` without an event would promise a narrowing that
    // cannot happen. Refused on create and on update, as a field error.
    $brand = $this->withBrand();

    $data = fn (NotificationAudience $audience, ?string $eventId, string $slug): ContentEntryData => new ContentEntryData(
        type: ContentType::Announcement,
        title: 'Doors open',
        slug: $slug,
        audience: Audience::Everyone,
        commentsEnabled: false,
        urgency: Urgency::Normal,
        eventId: $eventId,
        notificationAudience: $audience,
    );

    $refusal = function (callable $save): ?array {
        try {
            $save();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return null;
    };

    expect($refusal(fn () => app(CreateEntry::class)->handle($brand->id, $data(NotificationAudience::Registered, null, 'doors-open'))))
        ->toBe(['notificationAudience' => ['An event-bound audience needs an event on the announcement.']])
        ->and(ContentEntry::query()->where('slug', 'doors-open')->exists())->toBeFalse();

    $entry = app(CreateEntry::class)->handle($brand->id, $data(NotificationAudience::Members, null, 'doors-open'));

    expect($refusal(fn () => app(UpdateEntry::class)->handle($entry, $data(NotificationAudience::Admitted, null, 'doors-open'))))
        ->toBe(['notificationAudience' => ['An event-bound audience needs an event on the announcement.']])
        ->and($entry->refresh()->notification_audience)->toBe(NotificationAudience::Members);

    // With an event, the same choice saves.
    $eventId = '01JEVENTAAAA0000000000000A';
    $saved = app(UpdateEntry::class)->handle($entry, $data(NotificationAudience::Admitted, $eventId, 'doors-open'));

    expect($saved->notification_audience)->toBe(NotificationAudience::Admitted)
        ->and($saved->event_id)->toBe($eventId);
});

it('puts the body on the announcement only when the full-text switch is on', function (): void {
    // #354: the switch is the editor's intent that the text belongs in the
    // message. Same body on both entries, so the only difference the event can
    // reflect is the switch.
    $this->withBrand();

    $body = "Welcome to the new home of the LAN.\n\nYour account moved with you.";

    $withText = ContentEntry::factory()->announcement()->mailFullText()->create(['body' => $body]);
    $linkOnly = ContentEntry::factory()->announcement()->create(['body' => $body]);

    Event::fake([AnnouncementPublished::class]);

    app(PublishEntry::class)->handle($withText);
    app(PublishEntry::class)->handle($linkOnly);

    Event::assertDispatchedTimes(AnnouncementPublished::class, 2);
    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->entryId === $withText->id && $e->body === $body,
    );
    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->entryId === $linkOnly->id && $e->body === null,
    );
});

it('sends no body for a full-text announcement whose body is blank', function (): void {
    // Whitespace only would render an empty message block; "no body" is the
    // honest answer and Messaging falls back to title and link.
    $this->withBrand();

    $entry = ContentEntry::factory()->announcement()->mailFullText()->create(['body' => "  \n\t "]);

    Event::fake([AnnouncementPublished::class]);

    app(PublishEntry::class)->handle($entry);

    Event::assertDispatched(
        AnnouncementPublished::class,
        fn (AnnouncementPublished $e): bool => $e->entryId === $entry->id && $e->body === null,
    );
});

it('drops the full-text switch on an entry that is not an announcement', function (): void {
    // Like `urgency` (D-CNT-08): an intent nobody will read is not stored.
    $brand = $this->withBrand();

    $entry = app(CreateEntry::class)->handle($brand->id, new ContentEntryData(
        type: ContentType::News,
        title: 'Plain news',
        slug: 'plain-news',
        audience: Audience::Everyone,
        commentsEnabled: false,
        body: 'Some text.',
        mailFullText: true,
    ));

    expect($entry->refresh()->mail_full_text)->toBeFalse();
});

it('dispatches nothing when the publishing transaction rolls back', function (): void {
    // `event()` is not transactional (.ai/rules/app-modules-src.md): a caller
    // that publishes inside its own transaction and then fails must not have
    // told Messaging about an announcement that never went live.
    $this->withBrand();

    $entry = ContentEntry::factory()->announcement()->create();

    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);

    try {
        DB::transaction(function () use ($entry): void {
            app(PublishEntry::class)->handle($entry);

            throw new RuntimeException('a later step refused');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect($entry->refresh()->state)->toBe(PublicationState::Draft);
    Event::assertNotDispatched(ContentEntryPublished::class);
    Event::assertNotDispatched(AnnouncementPublished::class);
});

it('stores the moment it was handed in UTC, whatever zone it carried (#246)', function (): void {
    // The Action owns the transition, so it owns this invariant: Eloquent
    // formats a Carbon in whatever zone the instance carries, and
    // `content_entries.published_at` is a zone-less column — so a moment
    // parsed as `+02:00` would be written down as its own digits and read back
    // two hours wrong. The controller normalised it before this lived here;
    // any other caller would have reintroduced the bug (#246 review 11).
    $this->withBrand();

    $entry = ContentEntry::factory()->create();

    $moment = CarbonImmutable::parse('2099-06-08T22:00:00+02:00');

    $published = app(PublishEntry::class)->handle($entry, $moment);

    expect($published->published_at->utc()->toDateTimeString())->toBe('2099-06-08 20:00:00');
});

it('schedules a future publish rather than marking it live', function (): void {
    // "Is this live" should be answerable without arithmetic.
    $this->withBrand();

    $entry = ContentEntry::factory()->create();

    Event::fake([ContentEntryPublished::class]);

    $scheduled = app(PublishEntry::class)->handle($entry, now()->addDay());

    expect($scheduled->state)->toBe(PublicationState::Scheduled)
        ->and($scheduled->isLive())->toBeFalse();

    // Nothing is announced until it is actually live.
    Event::assertNotDispatched(ContentEntryPublished::class);
});

it('promotes a scheduled entry once its moment arrives', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->create();
    app(PublishEntry::class)->handle($entry, now()->addDay());

    travelTo(now()->addDays(2));

    Event::fake([ContentEntryPublished::class]);

    expect(app(PublishScheduledEntries::class)->handle())->toBe(1)
        ->and($entry->fresh()->state)->toBe(PublicationState::Published);

    // Announced when it goes live, not a day early.
    Event::assertDispatched(ContentEntryPublished::class);
});

it('does not resurrect an entry unpublished before its scheduled date', function (): void {
    // This is the whole reason Scheduled is a distinct state rather than a
    // published row with a future timestamp.
    $this->withBrand();

    $entry = ContentEntry::factory()->create();
    app(PublishEntry::class)->handle($entry, now()->addDay());
    app(UnpublishEntry::class)->handle($entry->fresh());

    travelTo(now()->addDays(2));

    expect(app(PublishScheduledEntries::class)->handle())->toBe(0)
        ->and($entry->fresh()->state)->toBe(PublicationState::Unpublished);
});

it('is idempotent when republishing', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->published()->create();

    Event::fake([ContentEntryPublished::class]);

    app(PublishEntry::class)->handle($entry);

    // Re-notifying everyone about yesterday's news is the failure mode here.
    Event::assertNotDispatched(ContentEntryPublished::class);
});

it('excludes drafts and future entries from the live scope', function (): void {
    $this->withBrand();

    ContentEntry::factory()->create();
    ContentEntry::factory()->published()->create();
    $scheduled = ContentEntry::factory()->create();
    app(PublishEntry::class)->handle($scheduled, now()->addWeek());

    expect(ContentEntry::query()->live()->count())->toBe(1);
});

it('accepts a comment from an account holder on a live entry', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->published()->withComments()->create();
    $userId = (string) Str::ulid();

    Event::fake([CommentPosted::class]);

    $comment = app(PostComment::class)->handle($entry, $userId, 'Looking forward to it.');

    expect($comment->state)->toBe(CommentState::Approved)
        ->and($comment->author_user_id)->toBe($userId);

    Event::assertDispatched(CommentPosted::class);
});

it('holds a comment for review when the brand pre-moderates', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->published()->withComments()->create();

    $comment = app(PostComment::class)->handle($entry, (string) Str::ulid(), 'Hello', preModerate: true);

    expect($comment->state)->toBe(CommentState::Pending)
        ->and($comment->isVisible())->toBeFalse();
});

it('refuses a comment when comments are disabled', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->published()->create();

    expect(fn () => app(PostComment::class)->handle($entry, (string) Str::ulid(), 'Hi'))
        ->toThrow(RuntimeException::class);
});

it('refuses a comment on an entry that is not live', function (): void {
    $this->withBrand();

    $entry = ContentEntry::factory()->withComments()->create();

    expect(fn () => app(PostComment::class)->handle($entry, (string) Str::ulid(), 'Hi'))
        ->toThrow(RuntimeException::class);
});

it('distinguishes hiding a public comment from rejecting a submission', function (): void {
    // A moderator reviewing their own history needs to know which they did.
    $this->withBrand();

    $approved = ContentComment::factory()->create();
    $pending = ContentComment::factory()->pending()->create();
    $moderator = (string) Str::ulid();

    Event::fake([CommentModerated::class]);

    app(ModerateComment::class)->handle($approved, CommentState::Hidden, $moderator);
    app(ModerateComment::class)->handle($pending, CommentState::Rejected, $moderator);

    expect($approved->fresh()->state)->toBe(CommentState::Hidden)
        ->and($pending->fresh()->state)->toBe(CommentState::Rejected)
        ->and($approved->fresh()->moderated_by_user_id)->toBe($moderator);

    Event::assertDispatchedTimes(CommentModerated::class, 2);
});

it('counts reports rather than recording who flagged', function (): void {
    // A moderator needs a queue ordered by attention, not a forensic record.
    $this->withBrand();

    $comment = ContentComment::factory()->create();

    app(ModerateComment::class)->report($comment);
    app(ModerateComment::class)->report($comment->fresh());

    expect($comment->fresh()->report_count)->toBe(2);
});

it('contributes its block to Platform registry rather than a parallel one', function (): void {
    $this->withBrand();

    expect(app(BlockRegistry::class)->resolveActive('latest-news'))
        ->toBeInstanceOf(LatestNewsBlock::class);
});

it('resolves the newest live news at render time, not at edit time', function (): void {
    // Storing entries in the block would freeze whichever articles were newest
    // the day an editor dropped it in.
    $this->withBrand();

    ContentEntry::factory()->published()->create(['title' => 'Older']);
    travelTo(now()->addMinute());
    ContentEntry::factory()->published()->create(['title' => 'Newer']);
    ContentEntry::factory()->create(['title' => 'Draft']);

    $props = (new LatestNewsBlock)->resolve(['limit' => 5]);

    expect($props['entries'])->toHaveCount(2)
        ->and($props['entries'][0]['title'])->toBe('Newer')
        ->and(collect($props['entries'])->pluck('title'))->not->toContain('Draft');
});

it('honours the block limit', function (): void {
    $this->withBrand();

    ContentEntry::factory()->published()->count(4)->create();

    expect((new LatestNewsBlock)->resolve(['limit' => 2])['entries'])->toHaveCount(2);
});
