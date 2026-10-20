<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Bounces\BounceEffectFailed;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\BounceOutcome;
use Konventix\Messaging\Bounces\BounceProcessor;
use Konventix\Messaging\Bounces\ProcessedBounce;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Gdpr\MessagingGdprHandler;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;

/**
 * #562 §7.2 step 3 and §7.4: the one pipeline behind the collector and the
 * ingest command. `bounceProcessor*` helpers are scoped to this file.
 */
function bounceProcessorRaw(string $fixture, MessageRecord $record, string $dsnAddress = 'erika@example.test'): string
{
    return messagingBounceFixture($fixture, messagingBounceValues((string) $record->getKey(), $dsnAddress));
}

function bounceProcessorRun(string $raw, ?CarbonImmutable $internalDate = null): ProcessedBounce
{
    return app(BounceProcessor::class)->process($raw, 'operator', $internalDate);
}

it('records a hard bounce and suppresses the address exactly as it was sent', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create(), 'Erika@Example.test');

    $result = bounceProcessorRun(bounceProcessorRaw('rfc3464-postfix-5.1.1.eml', $record));

    expect($result->outcome)->toBe(BounceOutcome::Recorded)
        ->and($result->kind)->toBe(BounceKind::Hard)
        ->and($result->outcome->folder())->toBe('Processed')
        ->and(Suppression::withoutBrandScope()->sole()->email)->toBe('Erika@Example.test')
        ->and(MailBounce::withoutBrandScope()->sole()->address)->toBe('Erika@Example.test')
        ->and($record->fresh()->status)->toBe(MessageStatus::Bounced);
});

it('treats the same bounce read twice as a duplicate', function (): void {
    $raw = bounceProcessorRaw('rfc3464-postfix-4.2.2-failed.eml', messagingSentDelivery(Brand::factory()->create()));

    bounceProcessorRun($raw);

    expect(bounceProcessorRun($raw)->outcome)->toBe(BounceOutcome::Duplicate)
        ->and(MailBounce::withoutBrandScope()->count())->toBe(1);
});

it('treats a re-read bounce without a Message-ID as a duplicate', function (): void {
    $raw = preg_replace('/^Message-Id: .*\n/m', '', bounceProcessorRaw('rfc3464-postfix-4.2.2-failed.eml', messagingSentDelivery(Brand::factory()->create())), 1);

    expect(bounceProcessorRun((string) $raw)->outcome)->toBe(BounceOutcome::Recorded)
        ->and(bounceProcessorRun((string) $raw)->outcome)->toBe(BounceOutcome::Duplicate)
        ->and(MailBounce::withoutBrandScope()->count())->toBe(1);
});

it('accepts an upper-cased VERP address and a Message-ID without VERP', function (string $fixture): void {
    $record = messagingSentDelivery(Brand::factory()->create());

    expect(bounceProcessorRun(bounceProcessorRaw($fixture, $record))->outcome)->toBe(BounceOutcome::Recorded);
})->with(['verp-uppercased.eml', 'verp-off-message-id-only.eml', 'gmail-5.1.1.eml', 'exim-text-550-x-failed-recipients.eml']);

it('changes nothing for a bounce it cannot attribute', function (string $fixture): void {
    $record = messagingSentDelivery(Brand::factory()->create());

    $result = bounceProcessorRun(bounceProcessorRaw($fixture, $record));

    expect($result->outcome)->toBe(BounceOutcome::Unattributed)
        ->and($result->outcome->folder())->toBe('Unrecognised')
        ->and(MailBounce::withoutBrandScope()->count())->toBe(0)
        ->and(Suppression::withoutBrandScope()->count())->toBe(0);
})->with(['verp-forged-signature.eml', 'dsn-no-headers-no-token.eml']);

it('changes nothing for a delivery row that is gone', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create());
    $raw = bounceProcessorRaw('rfc3464-postfix-5.1.1.eml', $record);
    MessageRecord::withoutBrandScope()->whereKey($record->getKey())->delete();

    expect(bounceProcessorRun($raw)->outcome)->toBe(BounceOutcome::Unattributed);
});

it('files delay notices and auto-replies as handled, and the rest as unrecognised', function (string $fixture, BounceOutcome $outcome): void {
    $record = messagingSentDelivery(Brand::factory()->create());

    expect(bounceProcessorRun(bounceProcessorRaw($fixture, $record))->outcome)->toBe($outcome)
        ->and(MailBounce::withoutBrandScope()->count())->toBe(0);
})->with([
    ['rfc3464-delayed-4.4.1.eml', BounceOutcome::Ignored],
    ['auto-reply-rfc3834.eml', BounceOutcome::Ignored],
    ['human-reply.eml', BounceOutcome::Unrecognised],
    ['arf-complaint.eml', BounceOutcome::Unrecognised],
    ['malformed-mime.eml', BounceOutcome::Malformed],
]);

it('judges a multi-recipient report by the block of the address the delivery went to', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create());

    $result = bounceProcessorRun(bounceProcessorRaw('dsn-multiple-recipients.eml', $record));

    expect($result->kind)->toBe(BounceKind::Soft)
        ->and(MailBounce::withoutBrandScope()->sole()->status_code)->toBe('4.2.2')
        ->and(Suppression::withoutBrandScope()->count())->toBe(0);
});

it('falls back to the IMAP internal date when the bounce\'s date is garbage', function (): void {
    // RecordBounce clamps a future date to now, so the clock must be past the fixture's.
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $record = messagingSentDelivery(Brand::factory()->create());
    $raw = str_replace('Date: Mon, 26 Oct 2026 10:15:03 +0100 (CET)', 'Date: not a date', bounceProcessorRaw('rfc3464-postfix-5.1.1.eml', $record));

    bounceProcessorRun($raw, CarbonImmutable::parse('2026-10-26 09:20:00', 'UTC'));

    expect(MailBounce::withoutBrandScope()->sole()->received_at->toIso8601String())->toBe('2026-10-26T09:20:00+00:00');
});

it('keys a bounce by its own Message-ID, lower-cased', function (): void {
    expect(BounceProcessor::bounceKey(' ABC@Example.org ', 'raw'))->toBe(hash('sha256', 'abc@example.org'))
        ->and(BounceProcessor::bounceKey(null, 'raw source'))->toBe(hash('sha256', 'raw source'));
});

it('surfaces a failing recording as BounceEffectFailed with the cause preserved', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create());
    app()->bind(AddSuppression::class, fn () => throw new RuntimeException('suppression list down'));

    try {
        bounceProcessorRun(bounceProcessorRaw('rfc3464-postfix-5.1.1.eml', $record));
        $this->fail('Expected BounceEffectFailed.');
    } catch (BounceEffectFailed $failure) {
        expect($failure->getPrevious())->toBeInstanceOf(RuntimeException::class)
            ->and($failure->getPrevious()->getMessage())->toBe('suppression list down');
    }
});

it('treats a bounce for an erased delivery as unattributed: no bounce row, no suppression', function (string $subject): void {
    $userId = (string) Str::ulid();
    $record = messagingSentDelivery(Brand::factory()->create());
    $record->forceFill(['recipient_id' => $subject === 'account' ? $userId : null])->save();
    $raw = bounceProcessorRaw('rfc3464-postfix-5.1.1.eml', $record);

    (new MessagingGdprHandler)->delete($subject === 'account' ? SubjectRef::forUser($userId) : SubjectRef::forEmail('erika@example.test'), DeletionMode::Erase);

    expect(bounceProcessorRun($raw)->outcome)->toBe(BounceOutcome::Unattributed)
        ->and(MailBounce::withoutBrandScope()->count())->toBe(0)
        ->and(Suppression::withoutBrandScope()->count())->toBe(0);
})->with(['account', 'address']);
