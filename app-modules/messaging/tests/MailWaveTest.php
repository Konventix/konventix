<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Messaging\Mail\MailQuotaScope;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Sending\SendAnnouncementTestMail;
use Konventix\Messaging\Sending\SummariseMailWave;
use Konventix\Platform\Models\Brand;
use Symfony\Component\Mime\Email;

/**
 * One announcement's mail wave from the outside (#354, spec §3 decisions 7
 * and 8): the summary Content's console reads, the estimate of when the
 * quota will have let the rest through, and the test send before
 * publishing. File-local helpers are prefixed `mailWave*`
 * (.ai/rules/tests.md).
 */
function mailWaveRow(Brand $brand, array $attributes = []): MessageRecord
{
    $record = MessageRecord::factory()->make($attributes);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

/**
 * The shared budget (a brand without a transport of its own, so the day is
 * a UTC day) at the given limits.
 */
function mailWaveScope(int $perHour, int $perDay): MailQuotaScope
{
    config(['messaging.mail_quota.per_hour' => $perHour, 'messaging.mail_quota.per_day' => $perDay]);

    return app(MailQuota::class)->scopeFor(Brand::factory()->create()->getKey());
}

it('counts a wave\'s mail rows by status and ignores other channels and other waves', function (): void {
    $brand = Brand::factory()->create();
    $now = CarbonImmutable::parse('2026-09-22 19:10:00', 'UTC');
    $wave = ['correlation_key' => 'entry:A', 'channel' => Channel::Mail];

    foreach (range(1, 3) as $ignored) {
        mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Sent, 'sent_at' => $now]);
    }

    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Failed]);
    // A digest hold (no hold reason) until 23:00, one until 20:00.
    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Held, 'hold_until' => '2026-09-22 23:00:00']);
    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Held, 'hold_until' => '2026-09-22 20:00:00']);
    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Skipped, 'status_reason' => 'undeliverable_address']);
    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Suppressed, 'status_reason' => 'preferences']);
    mailWaveRow($brand, [...$wave, 'status' => MessageStatus::Withheld, 'status_reason' => 'mail_allowlist']);

    // Not counted: the same wave's in-app rows, another wave, the test send.
    mailWaveRow($brand, ['correlation_key' => 'entry:A', 'channel' => Channel::InApp, 'status' => MessageStatus::Sent]);
    mailWaveRow($brand, ['correlation_key' => 'entry:A', 'channel' => Channel::InApp, 'status' => MessageStatus::Sent]);
    mailWaveRow($brand, ['correlation_key' => 'entry:B', 'channel' => Channel::Mail, 'status' => MessageStatus::Sent]);
    mailWaveRow($brand, ['correlation_key' => 'entry:A:test', 'channel' => Channel::Mail, 'status' => MessageStatus::Sent]);

    $summary = app(SummariseMailWave::class)->handle($brand->getKey(), 'entry:A', $now);

    // 3 + 1 + 2 + 1 + 1 + 1 = 9 mail rows under entry:A.
    expect($summary->sent)->toBe(3)
        ->and($summary->failed)->toBe(1)
        ->and($summary->held)->toBe(2)
        ->and($summary->skipped)->toBe(1)
        ->and($summary->suppressed)->toBe(1)
        ->and($summary->withheld)->toBe(1)
        ->and($summary->queued)->toBe(0)
        ->and($summary->total)->toBe(9)
        // Two pending fit into the current hour (estimate: 19:10), but the
        // digest hold only opens at 23:00 — the later of the two wins.
        ->and($summary->expectedDoneAt)->toBe('2026-09-22T23:00:00+00:00');
});

it('estimates 253 pending mails at 100 an hour to finish in the third window', function (): void {
    // Share 1.0: the arithmetic here is about windows, not the reserve.
    config(['messaging.mail_quota.bulk_share' => 1.0]);
    $scope = mailWaveScope(100, 500);

    // 100 in 19:xx, 100 in 20:xx, 53 in 21:xx → the 21:00 window.
    expect(app(MailQuota::class)->estimateDrain($scope, 253, CarbonImmutable::parse('2026-09-22 19:10:00', 'UTC'))?->toIso8601String())
        ->toBe('2026-09-22T21:00:00+00:00');
});

it('carries an estimate across the daily budget\'s midnight', function (): void {
    // Share 1.0: the arithmetic here is about windows, not the reserve.
    config(['messaging.mail_quota.bulk_share' => 1.0]);
    $scope = mailWaveScope(100, 150);

    // 22:xx sends 100 (day left 50), 23:xx sends 50 (day left 0), 00:00 is
    // a new UTC day: 100 (day left 50), 01:xx sends the last 3 → 01:00.
    expect(app(MailQuota::class)->estimateDrain($scope, 253, CarbonImmutable::parse('2026-09-22 22:10:00', 'UTC'))?->toIso8601String())
        ->toBe('2026-09-23T01:00:00+00:00');
});

it('leaves the transactional reserve out of the estimate', function (): void {
    // Default share 0.7: bulk limits floor(100 × 0.7) = 70 an hour and
    // floor(500 × 0.7) = 350 a day. 70 in 19:xx, 70 in 20:xx, 70 in 21:xx
    // (210 sent, day left 140), the last 43 in 22:xx → the 22:00 window.
    config(['messaging.mail_quota.bulk_share' => 0.7]);
    $scope = mailWaveScope(100, 500);

    expect(app(MailQuota::class)->estimateDrain($scope, 253, CarbonImmutable::parse('2026-09-22 19:10:00', 'UTC'))?->toIso8601String())
        ->toBe('2026-09-22T22:00:00+00:00');
});

it('says done now when the rest fits into the current hour', function (): void {
    // Share 1.0: the arithmetic here is about windows, not the reserve.
    config(['messaging.mail_quota.bulk_share' => 1.0]);
    $scope = mailWaveScope(100, 500);
    $brandId = Brand::factory()->create()->getKey();
    $now = CarbonImmutable::parse('2026-09-22 19:10:00', 'UTC');
    $quota = app(MailQuota::class);

    // 30 already sent this hour on the shared budget: 70 left, 60 fit.
    foreach (range(1, 30) as $ignored) {
        $quota->record($brandId, $now);
    }

    expect($quota->estimateDrain($scope, 60, $now)?->toIso8601String())->toBe('2026-09-22T19:10:00+00:00');
});

it('has no estimate when nothing is pending', function (): void {
    $brand = Brand::factory()->create();
    $scope = mailWaveScope(100, 500);
    $now = CarbonImmutable::parse('2026-09-22 19:10:00', 'UTC');

    mailWaveRow($brand, ['correlation_key' => 'entry:A', 'status' => MessageStatus::Sent, 'sent_at' => $now]);

    expect(app(MailQuota::class)->estimateDrain($scope, 0, $now))->toBeNull()
        ->and(app(SummariseMailWave::class)->handle($brand->getKey(), 'entry:A', $now)->expectedDoneAt)->toBeNull();
});

it('sends the test mail to each address with the full text and tags it as a test', function (): void {
    $brand = $this->withBrand();
    $entryId = (string) Str::ulid();

    $sent = app(SendAnnouncementTestMail::class)->handle(
        $brand->getKey(),
        $entryId,
        'willkommen',
        'Willkommen',
        "Hallo zusammen.\n\nDie Türen öffnen um 12 Uhr.",
        ['one@example.test', 'two@example.test'],
    );

    $mails = collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->map(fn ($message): Email => $message->getOriginalMessage());

    expect($sent)->toBe(2)
        ->and($mails)->toHaveCount(2)
        ->and($mails->map(fn (Email $mail): string => $mail->getTo()[0]->getAddress())->sort()->values()->all())
        ->toBe(['one@example.test', 'two@example.test'])
        ->and($mails->every(fn (Email $mail): bool => str_contains((string) $mail->getHtmlBody(), 'Die Türen öffnen um 12 Uhr.')))->toBeTrue();

    $rows = MessageRecord::withoutBrandScope()->get();

    // No recipient id: the topic resolves to mail only, one row per address.
    expect($rows)->toHaveCount(2);

    foreach ($rows as $row) {
        expect($row->correlation_key)->toBe("entry:{$entryId}:test")
            ->and($row->recipient_id)->toBeNull()
            ->and($row->channel)->toBe(Channel::Mail)
            ->and($row->status)->toBe(MessageStatus::Sent)
            ->and($row->topic_key)->toBe('content.announcements');
    }
});

it('counts only the test mails it could queue, not an address that can never receive mail', function (): void {
    $brand = $this->withBrand();
    $entryId = (string) Str::ulid();

    // Two addresses; `.invalid` is refused by SendMessage (skipped,
    // `undeliverable_address`), so one is queued.
    $sent = app(SendAnnouncementTestMail::class)->handle(
        $brand->getKey(),
        $entryId,
        'willkommen',
        'Willkommen',
        null,
        ['one@example.test', 'placeholder@pending.invalid'],
    );

    expect($sent)->toBe(1)
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1)
        ->and(MessageRecord::withoutBrandScope()->where('status', MessageStatus::Skipped)->count())->toBe(1);
});
