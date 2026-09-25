<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Commerce\Events\DunningLevelRaised;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Models\BrandDomain;

/**
 * The intent-event exception (ADR-0041 point 8): AnnouncementPublished and
 * DunningLevelRaised address Messaging without naming a template, so their
 * listeners live here — with Messaging-owned topics and wording.
 */
function intentEventsRecipient(string $brandId, string $email = 'erika@example.test'): string
{
    // An announcement reaches the brand's members (#354): the recipient
    // needs a membership of the announcing brand, not only a projection.
    return announcementWaveMember($brandId, $email, 'en');
}

function intentEventsDunning(string $brandId, ?string $email = 'billing@example.test', string $locale = 'de'): DunningLevelRaised
{
    return new DunningLevelRaised(
        invoiceId: (string) Str::ulid(),
        invoiceNumber: 'KVX-2026-00042',
        orderId: (string) Str::ulid(),
        brandId: $brandId,
        level: 2,
        daysOverdue: 15,
        raisedAt: now()->toIso8601String(),
        billingName: 'Beispiel GmbH',
        billingEmail: $email,
        totalGross: '119.00',
        currency: 'EUR',
        dueOn: '2026-08-01',
        locale: $locale,
    );
}

it('sends a dunning notice to the billing contact when a level is raised', function (): void {
    $brand = $this->withBrand();

    Mail::fake();

    event(intentEventsDunning($brand->getKey()));

    $row = MessageRecord::withoutBrandScope()->sole();
    expect($row->template_key)->toBe('messaging.dunning-notice')
        ->and($row->topic_key)->toBe('commerce.dunning')
        ->and($row->recipient_email)->toBe('billing@example.test')
        ->and($row->recipient_id)->toBeNull()
        ->and($row->status)->toBe(MessageStatus::Sent)
        ->and($row->payload['invoiceNumber'])->toBe('KVX-2026-00042');
});

it('sends the dunning notice in the invoice\'s frozen locale, not the brand\'s (ADR-0068 §6)', function (): void {
    $brand = $this->withBrand();
    $brand->forceFill(['locale' => 'de'])->save();

    // MAIL_MAILER=array keeps the sent message inspectable (the log row
    // stores no body unless the operator opted in).
    event(intentEventsDunning($brand->getKey(), locale: 'en'));

    $subjects = collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($message): ?string => $message->getOriginalMessage()->getSubject());

    expect(MessageRecord::withoutBrandScope()->sole()->recipient_locale)->toBe('en')
        ->and($subjects->all())->toBe(['Payment reminder 2 for invoice KVX-2026-00042']);
});

it('skips a dunning notice with no billing address rather than aborting the sweep', function (): void {
    $brand = $this->withBrand();

    Mail::fake();

    event(intentEventsDunning($brand->getKey(), email: null));

    expect(MessageRecord::withoutBrandScope()->count())->toBe(0);
});

it('holds a normal announcement for the digest window on every channel', function (): void {
    $brand = $this->withBrand();
    $first = intentEventsRecipient($brand->getKey());
    $second = intentEventsRecipient($brand->getKey(), 'max@example.test');

    Mail::fake();

    event(new AnnouncementPublished(
        entryId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'doors-open-at-noon',
        title: 'Doors open at noon',
        urgency: 'normal',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));

    $rows = MessageRecord::withoutBrandScope()->get();

    // Two recipients × the topic's three channels, all held: a normal
    // announcement coalesces, it does not burst.
    expect($rows)->toHaveCount(6)
        ->and($rows->pluck('status')->unique()->all())->toBe([MessageStatus::Held])
        ->and($rows->pluck('recipient_id')->unique()->sort()->values()->all())
        ->toBe(collect([$first, $second])->sort()->values()->all());

    Mail::assertNothingSent();
});

it('delivers an urgent announcement immediately, bell included', function (): void {
    $brand = $this->withBrand();
    $userId = intentEventsRecipient($brand->getKey());

    Mail::fake();

    event(new AnnouncementPublished(
        entryId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'hall-b-is-closed',
        title: 'Hall B is closed',
        urgency: 'urgent',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));

    // The bell rings at once; the mail is a wave's bulk mail, held for the
    // every-minute flush that paces it by the quota (#354), and leaves on
    // its next run — no digest window in between.
    expect(MessageRecord::withoutBrandScope()->where('channel', '!=', Channel::Mail)->pluck('status')->unique()->all())
        ->toBe([MessageStatus::Sent])
        ->and(MessageRecord::withoutBrandScope()->where('channel', Channel::Mail)->sole()->hold_reason)->toBe(MailQuota::HOLD_REASON);

    $this->artisan('messaging:flush-held')->assertSuccessful();

    expect(
        MessageRecord::withoutBrandScope()->pluck('status')->unique()->all(),
    )->toBe([MessageStatus::Sent]);

    $inbox = InboxNotification::withoutBrandScope()->sole();
    expect($inbox->recipient_id)->toBe($userId)
        ->and($inbox->title)->toBe('Hall B is closed')
        ->and($inbox->topic_key)->toBe('content.announcements');
});

it('links the announcement to the news entry on the brand\'s own host', function (): void {
    $brand = $this->withBrand();
    BrandDomain::factory()->for($brand)->create(['host' => 'sxlan.example', 'is_primary' => true]);
    intentEventsRecipient($brand->getKey());

    Mail::fake();

    event(new AnnouncementPublished(
        entryId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'hall-b-is-closed',
        title: 'Hall B is closed',
        urgency: 'urgent',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));

    // The listener runs on the queue with no request to derive a host from,
    // so the stored inbox URL is composed against the brand's domain — never
    // the application root — and every logged channel carries the same link.
    $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'http';
    $expected = $scheme.'://sxlan.example'.route('content.show', ['slug' => 'hall-b-is-closed'], absolute: false);

    expect(InboxNotification::withoutBrandScope()->sole()->url)->toBe($expected);

    $payloads = MessageRecord::withoutBrandScope()->pluck('payload');
    expect($payloads->pluck('url')->unique()->all())->toBe([$expected]);
});

it('falls back to the application\'s absolute route for a brand with no domain', function (): void {
    $brand = $this->withBrand();
    intentEventsRecipient($brand->getKey());

    Mail::fake();

    event(new AnnouncementPublished(
        entryId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        eventId: null,
        slug: 'doors-open-at-noon',
        title: 'Doors open at noon',
        urgency: 'urgent',
        audience: 'everyone',
        publishedAt: now()->toIso8601String(),
    ));

    expect(InboxNotification::withoutBrandScope()->sole()->url)
        ->toBe(route('content.show', ['slug' => 'doors-open-at-noon'], absolute: true))
        ->toStartWith('http');
});
