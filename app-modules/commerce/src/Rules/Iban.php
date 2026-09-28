<?php

declare(strict_types=1);

namespace Konventix\Commerce\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An IBAN as ISO 13616 defines it (ADR-0071 point 6): two letters, two
 * check digits, 11 to 30 alphanumerics, and a mod-97 remainder of 1 once
 * the first four characters move to the end and letters become 10–35.
 * The mod-97 check applies to every country; a SEPA country (LENGTHS)
 * must additionally have its registered length, while any other country
 * only needs the generic shape. Spaces and case are the payer-facing
 * grouping, not part of the number — `normalise()` is what gets stored.
 */
final class Iban implements ValidationRule
{
    /**
     * Registered IBAN lengths of the SEPA countries (ISO 13616 / SWIFT IBAN
     * registry).
     *
     * @var array<string, int>
     */
    private const array LENGTHS = [
        'AD' => 24,
        'AT' => 20,
        'BE' => 16,
        'BG' => 22,
        'CH' => 21,
        'CY' => 28,
        'CZ' => 24,
        'DE' => 22,
        'DK' => 18,
        'EE' => 20,
        'ES' => 24,
        'FI' => 18,
        'FR' => 27,
        'GB' => 22,
        'GI' => 23,
        'GR' => 27,
        'HR' => 21,
        'HU' => 28,
        'IE' => 22,
        'IS' => 26,
        'IT' => 27,
        'LI' => 21,
        'LT' => 20,
        'LU' => 20,
        'LV' => 21,
        'MC' => 27,
        'MT' => 31,
        'NL' => 18,
        'NO' => 15,
        'PL' => 28,
        'PT' => 25,
        'RO' => 24,
        'SE' => 24,
        'SI' => 19,
        'SK' => 24,
        'SM' => 27,
        'VA' => 22,
    ];

    public static function normalise(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $value));
    }

    public static function isValid(string $value): bool
    {
        $iban = self::normalise($value);

        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }

        $length = self::LENGTHS[substr($iban, 0, 2)] ?? null;

        if ($length !== null && strlen($iban) !== $length) {
            return false;
        }

        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;

        foreach (str_split($rearranged) as $character) {
            $digits = ctype_alpha($character) ? (string) (ord($character) - 55) : $character;

            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail(__('This is not a valid IBAN.'));
        }
    }
}
