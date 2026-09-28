<?php

declare(strict_types=1);

use Konventix\Commerce\Documents\GiroCodeImage;
use Konventix\Commerce\Settlement\GiroCodePayload;
use Konventix\Messaging\Data\AttachmentData;

/**
 * EPC069-12 version 002 ("GiroCode", SEPA credit transfer QR): the one
 * place the format lives (ADR-0071 point 5). The expected strings are the
 * reference — line by line: service tag, version, character set (1 =
 * UTF-8), identification, BIC, name, IBAN, amount, purpose, structured
 * reference, unstructured remittance. The trailing empty "information"
 * element is omitted together with its line feed, as EPC069-12 allows.
 */
it('builds the EPC069-12 v002 payload a banking app reads', function (): void {
    $payload = new GiroCodePayload(
        beneficiaryName: 'SXLAN e.V.',
        iban: 'DE89 3704 0044 0532 0130 00',
        bic: 'cobadeffxxx',
        amount: '119',
        remittance: 'KVX-2026-00042',
    );

    expect($payload->toString())->toBe(
        "BCD\n002\n1\nSCT\nCOBADEFFXXX\nSXLAN e.V.\nDE89370400440532013000\nEUR119.00\n\n\nKVX-2026-00042"
    );
});

it('leaves the BIC line empty when the brand gave none, and keeps UTF-8 names intact', function (): void {
    $payload = new GiroCodePayload(
        beneficiaryName: 'Verein Münster e.V.',
        iban: 'DE89370400440532013000',
        bic: null,
        amount: '35.7',
        remittance: 'RE 2026/7',
    );

    expect($payload->toString())->toBe(
        "BCD\n002\n1\nSCT\n\nVerein Münster e.V.\nDE89370400440532013000\nEUR35.70\n\n\nRE 2026/7"
    );
});

it('collapses line breaks so no field can shift the lines after it', function (): void {
    $payload = new GiroCodePayload(
        beneficiaryName: "SXLAN\r\ne.V.",
        iban: 'DE89370400440532013000',
        bic: ' ',
        amount: '10.00',
        remittance: "KVX\n2026\t00042",
    );

    expect(explode("\n", $payload->toString()))->toHaveCount(11)
        ->and($payload->toString())->toContain("\nSXLAN e.V.\n")
        ->and($payload->toString())->toEndWith("\nKVX 2026 00042")
        ->and($payload->toString())->toContain("SCT\n\nSXLAN");
});

it('refuses what EPC069-12 does not allow, at build time', function (array $overrides): void {
    $arguments = array_merge([
        'beneficiaryName' => 'SXLAN e.V.',
        'iban' => 'DE89370400440532013000',
        'bic' => null,
        'amount' => '10.00',
        'remittance' => 'KVX-2026-00042',
    ], $overrides);

    expect(fn () => new GiroCodePayload(...$arguments))->toThrow(InvalidArgumentException::class);
})->with([
    'empty name' => [['beneficiaryName' => '  ']],
    'name over 70' => [['beneficiaryName' => str_repeat('a', 71)]],
    'empty IBAN' => [['iban' => '']],
    'remittance over 140' => [['remittance' => str_repeat('x', 141)]],
    'zero amount' => [['amount' => '0.00']],
    'amount over the ceiling' => [['amount' => '1000000000.00']],
    'not a number' => [['amount' => 'ten']],
    'amount bcmath cannot parse' => [['amount' => '1e3']],
    'BIC of 7' => [['bic' => 'COBADEF']],
    'BIC of 12' => [['bic' => 'COBADEFFXXXX']],
]);

it('accepts a BIC of 8 or 11 characters (ISO 9362)', function (string $bic): void {
    $payload = new GiroCodePayload('SXLAN e.V.', 'DE89370400440532013000', $bic, '10.00', 'KVX-1');

    expect($payload->bic)->toBe($bic);
})->with([
    'eight' => ['COBADEFF'],
    'eleven' => ['COBADEFFXXX'],
]);

it('offers a payload only for a payable euro amount', function (): void {
    expect(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', null, '119.00', 'EUR', 'KVX-1'))
        ->toBeInstanceOf(GiroCodePayload::class)
        ->and(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', null, '119.00', 'CHF', 'KVX-1'))->toBeNull()
        ->and(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', null, '0.00', 'EUR', 'KVX-1'))->toBeNull()
        ->and(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', null, '-5.00', 'EUR', 'KVX-1'))->toBeNull()
        // A field the format cannot carry: no GiroCode, never an exception
        // on the payer's page.
        ->and(GiroCodePayload::forTransfer(str_repeat('a', 71), 'DE89370400440532013000', null, '10.00', 'EUR', 'KVX-1'))->toBeNull()
        ->and(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', 'COBADEF', '10.00', 'EUR', 'KVX-1'))->toBeNull()
        ->and(GiroCodePayload::forTransfer('SXLAN e.V.', 'DE89370400440532013000', null, '1e3', 'EUR', 'KVX-1'))->toBeNull();
});

it('renders an inline SVG small enough to ride as a mail attachment, and a PNG for the PDF', function (): void {
    $payload = new GiroCodePayload('SXLAN e.V.', 'DE89370400440532013000', 'COBADEFFXXX', '119.00', 'KVX-2026-00042');
    $images = new GiroCodeImage;

    $svg = $images->svg($payload);
    $png = $images->png($payload);

    expect($svg)->toStartWith('<svg')
        ->and(strlen($svg))->toBeLessThan(AttachmentData::MAX_INLINE_BYTES)
        ->and(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($images->pngDataUri($payload))->toStartWith('data:image/png;base64,');
});
