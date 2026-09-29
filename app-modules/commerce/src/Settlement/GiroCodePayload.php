<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use InvalidArgumentException;
use ValueError;

/**
 * The EPC QR code payload ("GiroCode"), EPC069-12 version 002, for a SEPA
 * credit transfer (ADR-0071 point 5): the one place the format lives. The
 * invoice PDF, the order page and the confirmation mail all render this
 * string and nothing else.
 *
 * Elements, one per line, UTF-8 (character set 1):
 *   1 `BCD` · 2 `002` · 3 `1` · 4 `SCT` · 5 BIC (optional since v002) ·
 *   6 beneficiary name (≤ 70) · 7 IBAN · 8 `EUR` + amount (0.01 to
 *   999999999.99, two decimals) · 9 purpose code (empty) · 10 structured
 *   reference (empty) · 11 unstructured remittance (≤ 140, the payment
 *   reference) · 12 information (empty, omitted with its line feed —
 *   EPC069-12 allows dropping trailing empty elements).
 *
 * Every field is folded onto one line before it is placed: a line break in
 * a holder name would shift every later element, so a banking app would
 * read the IBAN as the name. Over-long or missing fields throw here, at
 * build time, never at scan time.
 */
final readonly class GiroCodePayload
{
    public const int MAX_NAME = 70;

    public const int MAX_REMITTANCE = 140;

    public const string MIN_AMOUNT = '0.01';

    public const string MAX_AMOUNT = '999999999.99';

    public string $beneficiaryName;

    public string $iban;

    public ?string $bic;

    public string $amount;

    public string $remittance;

    public function __construct(
        string $beneficiaryName,
        string $iban,
        ?string $bic,
        string $amount,
        string $remittance,
    ) {
        $this->beneficiaryName = self::oneLine($beneficiaryName);
        $this->iban = strtoupper((string) preg_replace('/\s+/', '', $iban));
        $bic = strtoupper(self::oneLine((string) $bic));
        $this->bic = $bic === '' ? null : $bic;
        $this->remittance = self::oneLine($remittance);

        if ($this->beneficiaryName === '' || mb_strlen($this->beneficiaryName) > self::MAX_NAME) {
            throw new InvalidArgumentException('GiroCode beneficiary name must be 1 to 70 characters.');
        }

        if ($this->iban === '' || strlen($this->iban) > 34) {
            throw new InvalidArgumentException('GiroCode IBAN must be 1 to 34 characters.');
        }

        if ($this->bic !== null && ! in_array(strlen($this->bic), [8, 11], true)) {
            throw new InvalidArgumentException('GiroCode BIC must be 8 or 11 characters (ISO 9362).');
        }

        if (mb_strlen($this->remittance) > self::MAX_REMITTANCE) {
            throw new InvalidArgumentException('GiroCode remittance must be at most 140 characters.');
        }

        if (! self::isPayableAmount($amount)) {
            throw new InvalidArgumentException(sprintf('GiroCode amount [%s] is outside 0.01 to 999999999.99.', $amount));
        }

        $this->amount = bcadd($amount, '0', 2);
    }

    /**
     * The payload for a transfer the payer still owes, or null where a
     * GiroCode cannot express it: a currency other than euro (EPC069-12
     * is EUR-only), nothing to pay, or a field the format cannot carry.
     * The caller then shows the text block alone — never an exception on
     * a payer-facing page; the strict constructor is for callers that
     * build a payload on purpose.
     */
    public static function forTransfer(
        string $accountHolder,
        string $iban,
        ?string $bic,
        string $amount,
        string $currency,
        string $remittance,
    ): ?self {
        if ($currency !== 'EUR') {
            return null;
        }

        try {
            return new self($accountHolder, $iban, $bic, $amount, $remittance);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function toString(): string
    {
        return implode("\n", [
            'BCD',
            '002',
            '1',
            'SCT',
            $this->bic ?? '',
            $this->beneficiaryName,
            $this->iban,
            'EUR'.$this->amount,
            '',
            '',
            $this->remittance,
        ]);
    }

    /**
     * Whether the amount lies within 0.01 to 999999999.99. A numeric string
     * bcmath cannot parse (such as "1e3") raises ValueError there; it counts
     * as not payable, so the constructor keeps its one exception type.
     *
     * @phpstan-assert-if-true numeric-string $amount
     */
    private static function isPayableAmount(string $amount): bool
    {
        if (! is_numeric($amount)) {
            return false;
        }

        try {
            return bccomp($amount, self::MIN_AMOUNT, 2) >= 0
                && bccomp($amount, self::MAX_AMOUNT, 2) <= 0;
        } catch (ValueError) {
            return false;
        }
    }

    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
