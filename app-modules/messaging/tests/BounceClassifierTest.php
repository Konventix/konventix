<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Messaging\Bounces\BounceClassifier;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\Classification;
use Konventix\Messaging\Bounces\MalformedMail;
use Konventix\Messaging\Bounces\MimeMessageParser;

/**
 * #562 §7.3: the pure classifier over the sanitised corpus — kind, enhanced
 * status code and source per fixture, the soft list (D14), DSN before
 * auto-reply (D13), the recipient block choice and the references it hands
 * to attribution. `bounceClassifier*` helpers are scoped to this file.
 */
function bounceClassifierRun(string $fixture, ?string $deliveredTo = null, ?callable $edit = null): Classification
{
    $values = messagingBounceValues((string) Str::ulid(), 'erika@example.test');
    $raw = messagingBounceFixture($fixture, $values);
    $raw = $edit === null ? $raw : $edit($raw);

    return (new BounceClassifier)->classify((new MimeMessageParser)->parse($raw), $deliveredTo);
}

it('classifies the corpus', function (string $fixture, BounceKind $kind, ?string $status, ?string $source): void {
    $verdict = bounceClassifierRun($fixture);

    expect($verdict->kind)->toBe($kind)
        ->and($verdict->statusCode)->toBe($status)
        ->and($verdict->source)->toBe($source);
})->with([
    'postfix 5.1.1' => ['rfc3464-postfix-5.1.1.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'postfix 4.2.2 failed' => ['rfc3464-postfix-4.2.2-failed.eml', BounceKind::Soft, '4.2.2', 'dsn'],
    'postfix 5.2.2 mailbox full' => ['rfc3464-postfix-5.2.2-mailbox-full.eml', BounceKind::Soft, '5.2.2', 'dsn'],
    'delayed 4.4.1' => ['rfc3464-delayed-4.4.1.eml', BounceKind::Ignored, null, 'dsn'],
    'gmail 5.1.1' => ['gmail-5.1.1.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'gmail delay' => ['gmail-delay.eml', BounceKind::Ignored, null, 'dsn'],
    'outlook 5.1.10' => ['outlook-exo-5.1.10.eml', BounceKind::Hard, '5.1.10', 'dsn'],
    'outlook DMARC 5.7.26' => ['outlook-5.7.26-dmarc.eml', BounceKind::Soft, '5.7.26', 'dsn'],
    'exim 550 text' => ['exim-text-550-x-failed-recipients.eml', BounceKind::Hard, '5.1.1', 'heuristic'],
    'exim 452 text' => ['exim-text-452-quota.eml', BounceKind::Soft, '4.2.2', 'heuristic'],
    '550 phrase only' => ['text-550-user-unknown.eml', BounceKind::Hard, null, 'heuristic'],
    'status in the diagnostic only' => ['dsn-status-in-diagnostic-only.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'global delivery status' => ['dsn-message-global-delivery-status.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'several recipients, none known' => ['dsn-multiple-recipients.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'auto-reply RFC 3834' => ['auto-reply-rfc3834.eml', BounceKind::Ignored, null, null],
    'Outlook auto-reply in German' => ['auto-reply-outlook-de.eml', BounceKind::Ignored, null, null],
    'postfix bounce marked auto-replied (D13)' => ['postfix-bounce-with-auto-submitted.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'a human reply' => ['human-reply.eml', BounceKind::Unrecognised, null, null],
    'an ARF complaint' => ['arf-complaint.eml', BounceKind::Unrecognised, null, null],
    'VERP in upper case' => ['verp-uppercased.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'forged VERP signature' => ['verp-forged-signature.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'no token anywhere' => ['dsn-no-headers-no-token.eml', BounceKind::Hard, '5.1.1', 'dsn'],
    'VERP off, Message-ID only' => ['verp-off-message-id-only.eml', BounceKind::Hard, '5.1.1', 'dsn'],
]);

it('chooses the recipient block of the address the delivery went to', function (): void {
    $verdict = bounceClassifierRun('dsn-multiple-recipients.eml', 'Erika@Example.test');

    expect($verdict->kind)->toBe(BounceKind::Soft)
        ->and($verdict->statusCode)->toBe('4.2.2')
        ->and($verdict->finalRecipient)->toBe('erika@example.test');
});

it('hands the VERP detail and our Message-ID to attribution', function (): void {
    $values = messagingBounceValues((string) Str::ulid(), 'erika@example.test');
    $classify = fn (string $fixture): Classification => (new BounceClassifier)->classify((new MimeMessageParser)->parse(messagingBounceFixture($fixture, $values)));

    expect($classify('rfc3464-postfix-5.1.1.eml')->referenceCandidates)->toBe([$values['TOKEN']])
        ->and($classify('verp-uppercased.eml')->referenceCandidates)->toBe([strtoupper($values['TOKEN'])])
        ->and($classify('exim-text-550-x-failed-recipients.eml')->referenceCandidates)->toBe([$values['TOKEN']])
        ->and($classify('verp-off-message-id-only.eml')->referenceCandidates)->toBe([$values['TOKEN']])
        ->and($classify('verp-forged-signature.eml')->referenceCandidates)->toBe([$values['ULID'].'-aaaaaaaaaa'])
        ->and($classify('dsn-no-headers-no-token.eml')->referenceCandidates)->toBe([]);
});

it('keeps the diagnostic, the bounce\'s own Message-ID and its date', function (): void {
    $verdict = bounceClassifierRun('rfc3464-postfix-5.1.1.eml');

    expect($verdict->diagnostic)->toBe('smtp; 550 5.1.1 <erika@example.test>: Recipient address rejected: User unknown')
        ->and($verdict->bounceMessageId)->toBe('20261026091503.4XyZ1@mx.konventix.example')
        ->and($verdict->receivedAt?->toIso8601String())->toBe('2026-10-26T09:15:03+00:00');
});

it('leaves the date out when the bounce carries garbage', function (): void {
    $verdict = bounceClassifierRun(
        'rfc3464-postfix-5.1.1.eml',
        edit: fn (string $raw): string => str_replace('Date: Mon, 26 Oct 2026 10:15:03 +0100 (CET)', 'Date: not a date', $raw),
    );

    expect($verdict->receivedAt)->toBeNull()
        ->and($verdict->kind)->toBe(BounceKind::Hard);
});

it('cuts the diagnostic to 500 characters without control characters', function (): void {
    $verdict = bounceClassifierRun(
        'rfc3464-postfix-5.1.1.eml',
        edit: fn (string $raw): string => str_replace("    User unknown\n", '    User unknown '.str_repeat("x\x07", 400)."\n", $raw),
    );

    expect(mb_strlen((string) $verdict->diagnostic))->toBe(500)
        ->and($verdict->diagnostic)->not->toContain("\x07");
});

it('refuses the malformed fixture at the parser', function (): void {
    expect(fn () => bounceClassifierRun('malformed-mime.eml'))->toThrow(MalformedMail::class);
});

it('sorts enhanced status codes into hard and soft (D14)', function (string $code, ?BounceKind $kind): void {
    expect(BounceClassifier::kindForStatus($code))->toBe($kind);
})->with([
    ['4.2.2', BounceKind::Soft], ['4.4.7', BounceKind::Soft],
    ['5.2.2', BounceKind::Soft], ['5.2.3', BounceKind::Soft], ['5.4.7', BounceKind::Soft],
    ['5.3.0', BounceKind::Soft], ['5.5.1', BounceKind::Soft], ['5.6.0', BounceKind::Soft],
    ['5.7.1', BounceKind::Soft], ['5.7.26', BounceKind::Soft],
    ['5.0.0', BounceKind::Hard], ['5.1.1', BounceKind::Hard], ['5.1.10', BounceKind::Hard],
    ['5.2.0', BounceKind::Hard], ['5.2.1', BounceKind::Hard], ['5.2.4', BounceKind::Hard],
    ['5.4.4', BounceKind::Hard], ['5.4.1', BounceKind::Hard],
    ['2.0.0', null], ['nonsense', null],
    ['5.x.1', null], ['4.a.b', null], ['5.1.', null], [' 5.1.1', null],
]);

it('reads a status code in the diagnostic only beside an SMTP reply or right after the type, never inside an IP address', function (string $diagnostic, BounceKind $kind, ?string $status): void {
    $verdict = bounceClassifierRun(
        'dsn-status-in-diagnostic-only.eml',
        edit: fn (string $raw): string => str_replace('Diagnostic-Code: smtp; 550 5.1.1 <erika@example.test>: user unknown', 'Diagnostic-Code: '.$diagnostic, $raw),
    );

    expect($verdict->kind)->toBe($kind)
        ->and($verdict->statusCode)->toBe($status);
})->with([
    'an IPv4 address' => ['X-Postfix; connect to 10.5.1.1[10.5.1.1]:25: Connection refused', BounceKind::Unrecognised, null],
    'an address ending in 4.4.7' => ['X-Postfix; connect to 192.4.4.7[192.4.4.7]:25: Connection timed out', BounceKind::Unrecognised, null],
    'an SMTP reply' => ['smtp; 550-5.1.1 The account does not exist', BounceKind::Hard, '5.1.1'],
    'right after the type' => ['smtp; 5.1.1 mailbox unknown', BounceKind::Hard, '5.1.1'],
]);

it('ignores an auto-reply that arrives with an empty Return-Path and no SMTP code', function (): void {
    $verdict = bounceClassifierRun(
        'auto-reply-rfc3834.eml',
        edit: fn (string $raw): string => str_replace('Return-Path: <erika@example.test>', 'Return-Path: <>', $raw),
    );

    expect($verdict->kind)->toBe(BounceKind::Ignored);
});

it('still files a mailer-daemon text without a code as unrecognised, even when it is marked auto-replied', function (): void {
    $verdict = bounceClassifierRun(
        'auto-reply-rfc3834.eml',
        edit: fn (string $raw): string => str_replace('From: Erika Muster <erika@example.test>', 'From: MAILER-DAEMON@mx.recipient.example', $raw),
    );

    expect($verdict->kind)->toBe(BounceKind::Unrecognised);
});

it('classifies a whole DSN with CRLF line ends like the LF one', function (): void {
    $values = messagingBounceValues((string) Str::ulid(), 'erika@example.test');
    $raw = str_replace("\n", "\r\n", messagingBounceFixture('rfc3464-postfix-5.1.1.eml', $values));

    $verdict = (new BounceClassifier)->classify((new MimeMessageParser)->parse($raw), 'erika@example.test');

    expect($verdict->kind)->toBe(BounceKind::Hard)
        ->and($verdict->statusCode)->toBe('5.1.1')
        ->and($verdict->finalRecipient)->toBe('erika@example.test')
        ->and($verdict->referenceCandidates)->toBe([$values['TOKEN']])
        ->and($verdict->bounceMessageId)->toBe('20261026091503.4XyZ1@mx.konventix.example');
});
