<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Enums\NotificationAudience;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Listeners\SendAnnouncementNotifications;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Whom an announcement's wave reaches (#25, #102): the notification
 * audience the editor chose — every member, the event's confirmed
 * registrants or its ticket holders — always narrowed to the brand's active
 * members; with no event, all members and a warning. File-local helpers are
 * prefixed `announcementAudience*` (.ai/rules/tests.md).
 */

/**
 * Brand A's cast around events X and Y, plus one outsider. Returns the user
 * ids keyed by the address's local part.
 *
 * @return array<string, string>
 */
function announcementAudienceCast(Brand $a, Brand $b, string $x, string $y): array
{
    $typeX = RegistrationType::factory()->forEvent($x)->create();
    $typeY = RegistrationType::factory()->forEvent($y)->create();

    $ids = [];
    foreach (['reg', 'sub', 'cancel', 'regy', 'holder', 'revoked', 'member'] as $name) {
        $ids[$name] = announcementWaveMember($a->getKey(), $name.'@example.test', 'de');
    }
    $ids['locked'] = announcementWaveMember($a->getKey(), 'locked@example.test', 'de', User::factory()->locked()->create(['email' => 'locked@example.test']));
    $ids['outsider'] = announcementWaveMember($b->getKey(), 'outsider@example.test', 'de');

    // Two confirmed registrations for X: still one mail.
    Registration::factory()->forType($typeX)->forRegistrant($ids['reg'])->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($ids['reg'])->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($ids['sub'])->create();
    Registration::factory()->forType($typeX)->forRegistrant($ids['cancel'])->cancelled()->create();
    Registration::factory()->forType($typeY)->forRegistrant($ids['regy'])->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($ids['locked'])->confirmed()->create();
    // Brand A's registration, but the account is no member of A.
    Registration::factory()->forType($typeX)->forRegistrant($ids['outsider'])->confirmed()->create();

    Admission::factory()->assigned($ids['holder'])->create(['event_id' => $x]);
    Admission::factory()->assigned($ids['revoked'])->revoked()->create(['event_id' => $x]);

    return $ids;
}

function announcementAudienceEntry(NotificationAudience $audience, ?string $eventId): ContentEntry
{
    return ContentEntry::factory()->announcement(Urgency::Urgent)->notificationAudience($audience)->create([
        'title' => 'Einlass',
        'body' => 'Die Türen öffnen um 12 Uhr.',
        'event_id' => $eventId,
    ]);
}

/**
 * Publish and run the minute flush that releases the held bulk mail (#354).
 */
function announcementAudiencePublish(ContentEntry $entry): ContentEntry
{
    $published = app(PublishEntry::class)->handle($entry);
    test()->artisan('messaging:flush-held')->assertSuccessful();

    return $published;
}

/**
 * The sent mail's `To` addresses, sorted, one entry per mail.
 *
 * @return list<string>
 */
function announcementAudienceMails(): array
{
    $addresses = collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($sent): string => $sent->getOriginalMessage()->getTo()[0]->getAddress())
        ->sort()
        ->values()
        ->all();

    return $addresses;
}

// Brand A's eight members minus `locked@` (not active); `outsider@` is no
// member of A. Seven, urgent bulk and below the bulk share of the hourly
// budget, so all are released by one flush.
const ANNOUNCEMENT_AUDIENCE_MEMBERS = [
    'cancel@example.test', 'holder@example.test', 'member@example.test', 'reg@example.test',
    'regy@example.test', 'revoked@example.test', 'sub@example.test',
];

it('notifies exactly the chosen audience', function (NotificationAudience $audience, array $expected): void {
    $a = $this->withBrand();
    $b = Brand::factory()->create();
    $x = (string) Str::ulid();
    announcementAudienceCast($a, $b, $x, (string) Str::ulid());

    announcementAudiencePublish(announcementAudienceEntry($audience, $x));

    expect(announcementAudienceMails())->toBe($expected);
})->with([
    'members' => [NotificationAudience::Members, ANNOUNCEMENT_AUDIENCE_MEMBERS],
    // Confirmed for X: `sub@`/`cancel@` are not confirmed, `regy@` is for
    // Y, `locked@` is narrowed out, `outsider@` is no member; `reg@`'s two
    // registrations make one mail.
    'registered' => [NotificationAudience::Registered, ['reg@example.test']],
    // Assigned holders of X: `revoked@`'s admission is revoked.
    'admitted' => [NotificationAudience::Admitted, ['holder@example.test']],
]);

it('falls back to all members with a warning when the audience needs an event and the entry has none', function (): void {
    $a = $this->withBrand();
    announcementAudienceCast($a, Brand::factory()->create(), (string) Str::ulid(), (string) Str::ulid());

    Log::spy();

    // Built directly: the editor refuses this combination, but an entry
    // whose event was cleared afterwards, or a replayed event, can carry it.
    $entry = announcementAudienceEntry(NotificationAudience::Registered, null);
    announcementAudiencePublish($entry);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Announcement audience needs an event; notifying all members instead.'
            && $context['entry_id'] === $entry->id
            && $context['audience'] === 'registered')
        ->once();

    expect(announcementAudienceMails())->toBe(ANNOUNCEMENT_AUDIENCE_MEMBERS);
});

it('warns when an event-based audience reaches nobody', function (): void {
    $a = $this->withBrand();
    announcementAudienceCast($a, Brand::factory()->create(), (string) Str::ulid(), (string) Str::ulid());

    Log::spy();

    // An event id nobody is registered for — a typo, or another brand's event.
    $unknown = (string) Str::ulid();
    $entry = announcementAudienceEntry(NotificationAudience::Admitted, $unknown);
    announcementAudiencePublish($entry);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Announcement audience is empty; nobody notified.'
            && $context['entry_id'] === $entry->id
            && $context['audience'] === 'admitted'
            && $context['event_id'] === $unknown)
        ->once();

    expect(announcementAudienceMails())->toBe([]);
});

it('notifies nobody twice when the audience widens and the entry is published again', function (): void {
    $a = $this->withBrand();
    $x = (string) Str::ulid();
    announcementAudienceCast($a, Brand::factory()->create(), $x, (string) Str::ulid());

    $entry = announcementAudiencePublish(announcementAudienceEntry(NotificationAudience::Registered, $x));
    expect(announcementAudienceMails())->toBe(['reg@example.test']);

    app(UnpublishEntry::class)->handle($entry);
    $entry->refresh()->forceFill(['notification_audience' => NotificationAudience::Members])->save();
    announcementAudiencePublish($entry->refresh());

    // The correlation key is per entry: `reg@` already holds its mail row,
    // the six others are new — seven mails in total, `reg@` once.
    expect(announcementAudienceMails())->toBe(ANNOUNCEMENT_AUDIENCE_MEMBERS);
});

it('reads members from an event queued before the audience existed', function (): void {
    $a = $this->withBrand();
    $x = (string) Str::ulid();
    announcementAudienceCast($a, Brand::factory()->create(), $x, (string) Str::ulid());

    // What `unserialize()` of a job queued before this release yields: every
    // property but `notificationAudience`, which stays uninitialised.
    $reflection = new ReflectionClass(AnnouncementPublished::class);
    $event = $reflection->newInstanceWithoutConstructor();
    foreach ([
        'entryId' => (string) Str::ulid(),
        'brandId' => $a->getKey(),
        'eventId' => $x,
        'slug' => 'einlass',
        'title' => 'Einlass',
        'urgency' => 'urgent',
        'audience' => 'everyone',
        'publishedAt' => now()->toIso8601String(),
        'body' => null,
    ] as $property => $value) {
        (new ReflectionProperty($event, $property))->setValue($event, $value);
    }

    app(SendAnnouncementNotifications::class)->handle($event);
    $this->artisan('messaging:flush-held')->assertSuccessful();

    expect(announcementAudienceMails())->toBe(ANNOUNCEMENT_AUDIENCE_MEMBERS);
});
