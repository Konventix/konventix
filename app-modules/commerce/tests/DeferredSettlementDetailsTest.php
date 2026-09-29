<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Rules\Iban;

/**
 * ADR-0071 point 6: the brand's bank details and the on-site sentence, each
 * validated by one Data object (ADR-0009). IBAN validity is ISO 13616
 * mod-97, not a shape guess.
 */
it('accepts an IBAN whose mod-97 checksum holds, in any spacing or case', function (string $iban): void {
    expect(Iban::isValid($iban))->toBeTrue();
})->with([
    'grouped' => 'DE89 3704 0044 0532 0130 00',
    'lower case' => 'de89370400440532013000',
    'british' => 'GB82WEST12345698765432',
    'shortest country' => 'NO9386011117947',
    'austrian' => 'AT611904300234573201',
    'dutch' => 'NL91ABNA0417164300',
]);

it('refuses an IBAN that fails the checksum or the shape', function (string $iban): void {
    expect(Iban::isValid($iban))->toBeFalse();
})->with([
    'one digit off' => 'DE89370400440532013001',
    'too short' => 'DE00',
    'prose' => 'not an iban',
    'too long' => 'DE89370400440532013000999999999999999',
    'austrian with a checksum but one digit too many' => 'AT3319043002345732011',
]);

it('holds a wrong-length SEPA IBAN to its registered length, not just to mod-97', function (): void {
    $iban = 'AT3319043002345732011';
    $rearranged = substr($iban, 4).substr($iban, 0, 4);
    $numeric = preg_replace_callback('/[A-Z]/', fn (array $m): string => (string) (ord($m[0]) - 55), $rearranged);

    $remainder = array_reduce(str_split((string) $numeric), fn (int $carry, string $digit): int => ($carry * 10 + (int) $digit) % 97, 0);

    expect($remainder)->toBe(1)
        ->and(strlen($iban))->toBe(21)
        ->and(Iban::isValid($iban))->toBeFalse();
});

it('normalises an IBAN to upper case without spaces', function (): void {
    expect(Iban::normalise(' de89 3704 0044 0532 0130 00 '))->toBe('DE89370400440532013000');
});

it('names every invalid bank transfer field at once', function (): void {
    try {
        BankTransferDetailsData::validateAndCreate([
            'accountHolder' => 'SXLAN e.V.',
            'iban' => 'DE89370400440532013001',
            'bic' => 'COBA',
            'bankName' => 'Commerzbank',
            'paymentWindowDays' => 61,
        ]);
        $this->fail('Invalid details were accepted.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toEqualCanonicalizing(['iban', 'bic', 'paymentWindowDays']);
    }
});

it('stores bank details normalised, with a blank BIC as null', function (): void {
    $data = BankTransferDetailsData::validateAndCreate([
        'accountHolder' => '  SXLAN e.V. ',
        'iban' => 'de89 3704 0044 0532 0130 00',
        'bic' => '',
        'bankName' => 'Commerzbank',
        'paymentWindowDays' => 14,
    ]);

    expect($data->toDetails())->toBe([
        'account_holder' => 'SXLAN e.V.',
        'iban' => 'DE89370400440532013000',
        'bic' => null,
        'bank_name' => 'Commerzbank',
        'payment_window_days' => 14,
    ]);
});

it('reads stored details back, and a row without them as the defaults', function (): void {
    $stored = [
        'account_holder' => 'SXLAN e.V.',
        'iban' => 'DE89370400440532013000',
        'bic' => 'COBADEFFXXX',
        'bank_name' => 'Commerzbank',
        'payment_window_days' => 10,
    ];

    expect(BankTransferDetailsData::ofDetails($stored)->toDetails())->toBe($stored)
        ->and(BankTransferDetailsData::ofDetails([])->paymentWindowDays)->toBe(BankTransferDetailsData::DEFAULT_PAYMENT_WINDOW_DAYS);
});

it('caps the on-site sentence at 500 characters and stores a blank one as null', function (): void {
    expect(fn () => OnSiteDetailsData::validateAndCreate(['instructions' => str_repeat('x', 501)]))
        ->toThrow(ValidationException::class);

    expect(OnSiteDetailsData::validateAndCreate(['instructions' => '   '])->toDetails())->toBe(['instructions' => null])
        ->and(OnSiteDetailsData::validateAndCreate(['instructions' => ' Kasse im Foyer '])->toDetails())->toBe(['instructions' => 'Kasse im Foyer'])
        ->and(OnSiteDetailsData::ofDetails([])->instructions)->toBeNull();
});
