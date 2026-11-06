<?php

declare(strict_types=1);

use Illuminate\Events\CallQueuedListener;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Listeners\SendAnnouncementNotifications;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Models\Brand;
use Symfony\Component\Mime\Email;

/**
 * An announcement's wave (#354): exactly the active members of the
 * announcing brand, each once per entry, in their own language, with the
 * full text as escaped paragraphs when the editor asked for it. File-local
 * helpers are prefixed `announcementWave*` (.ai/rules/tests.md).
 */
function announcementWaveEntry(string $body, Urgency $urgency = Urgency::Urgent): ContentEntry
{
    $entry = ContentEntry::factory()->announcement($urgency)->mailFullText()->create([
        'title' => 'Willkommen',
        'body' => $body,
    ]);

    $published = app(PublishEntry::class)->handle($entry);

    // A wave's mail is written held for the every-minute flush, which paces
    // it by the quota (#354); run that minute here.
    test()->artisan('messaging:flush-held')->assertSuccessful();

    return $published;
}

/**
 * The sent mail keyed by recipient address.
 *
 * @return Collection<string, Email>
 */
function announcementWaveMails(): Collection
{
    return collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($sent): Email => $sent->getOriginalMessage())
        ->keyBy(fn (Email $mail): string => $mail->getTo()[0]->getAddress());
}

it('mails every member of the brand exactly once, in full and in their own language, and nobody else', function (): void {
    $brandA = $this->withBrand();
    $brandB = Brand::factory()->create();

    announcementWaveMember($brandA->getKey(), 'de@example.test', 'de');
    announcementWaveMember($brandA->getKey(), 'en@example.test', 'en');
    $dual = announcementWaveMember($brandA->getKey(), 'dual@example.test', 'de');
    announcementWaveMember($brandB->getKey(), 'dual@example.test', 'de', User::query()->findOrFail($dual));
    $placeholder = announcementWaveMember($brandA->getKey(), 'steam-76561198000000354@pending.invalid', 'de');
    $locked = announcementWaveMember($brandA->getKey(), 'locked@example.test', 'de', User::factory()->locked()->create(['email' => 'locked@example.test']));
    $onlyB = announcementWaveMember($brandB->getKey(), 'b-only@example.test', 'de');

    $entry = announcementWaveEntry("Hallo zusammen.\n\nDie Türen öffnen um 12 Uhr.\nBringt Kabel mit.");

    $mails = announcementWaveMails();

    // Brand A's five members minus the locked account (not in the
    // audience) minus the placeholder (mail skipped, never sent): three.
    // The dual member is one address, mailed once.
    expect($mails->keys()->sort()->values()->all())
        ->toBe(['de@example.test', 'dual@example.test', 'en@example.test']);

    $de = (string) $mails['de@example.test']->getHtmlBody();
    expect($de)->toContain('Neue Ankündigung')
        ->toContain('Hallo zusammen.')
        ->toContain('Die Türen öffnen um 12 Uhr.<br>')
        ->toContain('Bringt Kabel mit.<br>')
        ->and((string) $mails['en@example.test']->getHtmlBody())->toContain('New announcement');

    $rows = MessageRecord::withoutBrandScope()->get();
    expect($rows->pluck('correlation_key')->unique()->all())->toBe(['entry:'.$entry->id]);

    $placeholderMail = $rows->where('recipient_id', $placeholder)->where('channel', Channel::Mail)->sole();
    expect($placeholderMail->status)->toBe(MessageStatus::Skipped)
        ->and($placeholderMail->status_reason)->toBe('undeliverable_address')
        ->and(InboxNotification::withoutBrandScope()->where('recipient_id', $placeholder)->count())->toBe(1);

    expect($rows->where('recipient_id', $onlyB))->toHaveCount(0)
        ->and($rows->where('recipient_id', $locked))->toHaveCount(0);
});

it('sends no second mail when the event is replayed or the entry is unpublished and published again', function (): void {
    $brand = $this->withBrand();
    announcementWaveMember($brand->getKey(), 'erika@example.test', 'de');
    announcementWaveMember($brand->getKey(), 'max@example.test', 'en');

    $entry = announcementWaveEntry('Die Türen öffnen um 12 Uhr.');

    $before = MessageRecord::withoutBrandScope()->count();
    // Two members × the topic's three channels.
    expect($before)->toBe(6);

    event(new AnnouncementPublished(
        entryId: $entry->id,
        brandId: $entry->brand_id,
        eventId: $entry->event_id,
        slug: $entry->slug,
        title: $entry->title,
        urgency: 'urgent',
        audience: $entry->audience->value,
        publishedAt: $entry->published_at->toIso8601String(),
        body: $entry->body,
    ));

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before);

    app(UnpublishEntry::class)->handle($entry);
    app(PublishEntry::class)->handle($entry->refresh());

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before)
        ->and(announcementWaveMails())->toHaveCount(2);
});

it('escapes the body instead of rendering it', function (): void {
    $brand = $this->withBrand();
    announcementWaveMember($brand->getKey(), 'erika@example.test', 'de');

    announcementWaveEntry('<script>alert(1)</script>');

    $html = (string) announcementWaveMails()->sole()->getHtmlBody();

    expect($html)->toContain('&lt;script&gt;')
        ->not->toContain('<script>');
});

it('keeps going when a member has no recipient projection', function (): void {
    $brand = $this->withBrand();
    announcementWaveMember($brand->getKey(), 'erika@example.test', 'de');

    // A member Messaging never heard of: no `UserRegistered`, so no row in
    // the recipient read model.
    $unprojected = User::factory()->create(['email' => 'ghost@example.test']);
    BrandMembership::factory()->create(['user_id' => $unprojected->getKey()]);

    Log::spy();

    $entry = announcementWaveEntry('Die Türen öffnen um 12 Uhr.');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Announcement member has no recipient projection; skipped.'
            && $context['entry_id'] === $entry->id
            && $context['brand_id'] === $brand->getKey()
            && $context['count'] === 1
            && $context['user_ids'] === [(string) $unprojected->getKey()])
        ->once();

    expect(announcementWaveMails()->keys()->all())->toBe(['erika@example.test'])
        ->and(MessageRecord::withoutBrandScope()->where('recipient_id', $unprojected->getKey())->count())->toBe(0);
});

it('queues one wave per entry at a time, retried where it stopped, after the commit (#719)', function (): void {
    $brand = $this->withBrand();
    Queue::fake();
    $this->freezeTime();

    $entryId = (string) Str::ulid();
    event(new AnnouncementPublished(
        entryId: $entryId,
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'doors-open-at-noon',
        title: 'Doors open at noon',
        urgency: 'urgent',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));

    // A second wave of the same entry waits for the lock (overlap across
    // workers). Retries are bounded by 30 minutes, not a count — lock
    // releases count as attempts; the lock expires after 90 s (the 75 s
    // timeout ≤ 90 ≤ retry_after), so a re-delivered timed-out wave finds it
    // free and the correlation-key read resumes it. Exceptions back off
    // 30 s, then 120 s.
    Queue::assertPushed(CallQueuedListener::class, function (CallQueuedListener $job) use ($entryId): bool {
        $locks = collect($job->middleware)->filter(fn (object $middleware): bool => $middleware instanceof WithoutOverlapping);

        return $job->class === SendAnnouncementNotifications::class
            && $job->afterCommit === true
            && $job->tries === null
            && $job->retryUntil?->getTimestamp() === now()->addMinutes(30)->getTimestamp()
            && $job->backoff === [30, 120]
            && $locks->count() === 1
            && $locks->sole()->key === 'announcement-wave:'.$entryId
            && $locks->sole()->releaseAfter === 30
            && $locks->sole()->expiresAfter === 90;
    });
});

it('logs at most twenty unprojected member ids per chunk, with the full count', function (): void {
    $brand = $this->withBrand();

    // 21 members with no recipient projection: count 21, ids capped at 20.
    foreach (range(1, 21) as $ignored) {
        BrandMembership::factory()->create(['user_id' => User::factory()->create()->getKey()]);
    }

    Log::spy();

    announcementWaveEntry('Die Türen öffnen um 12 Uhr.');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Announcement member has no recipient projection; skipped.'
            && $context['count'] === 21
            && count($context['user_ids']) === 20)
        ->once();
});

it('still mails a member whose earlier attempt stopped after the in-app row', function (): void {
    $brand = $this->withBrand();
    $member = announcementWaveMember($brand->getKey(), 'erika@example.test', 'de');
    $entryId = (string) Str::ulid();

    // A worker killed between the channels: the in-app row of this wave
    // exists, the mail row was never written. Only a mail row counts as
    // done for the mail, so the retry still sends it.
    MessageRecord::factory()->create([
        'recipient_id' => $member,
        'recipient_email' => 'erika@example.test',
        'channel' => Channel::InApp,
        'template_key' => 'messaging.announcement',
        'topic_key' => 'content.announcements',
        'correlation_key' => 'entry:'.$entryId,
    ]);

    event(new AnnouncementPublished(
        entryId: $entryId,
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'doors-open-at-noon',
        title: 'Doors open at noon',
        urgency: 'urgent',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));
    $this->artisan('messaging:flush-held')->assertSuccessful();

    expect(announcementWaveMails()->keys()->all())->toBe(['erika@example.test'])
        ->and(MessageRecord::withoutBrandScope()->where('recipient_id', $member)->where('channel', Channel::Mail)->count())->toBe(1);
});
