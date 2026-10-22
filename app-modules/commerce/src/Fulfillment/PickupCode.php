<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

/**
 * The pickup code of a paid pickup order (F5c, D-COM-22, ADR-0087 point 5):
 * what a guest shows, reads out or types at the pickup point. Opaque — it
 * identifies the order and nothing else, is not derived from the order id,
 * the ticket or the buyer, and carries no signature: the lookup is online
 * only, behind a person's or a device's authority, and whoever shows the code
 * collects (D-COM-23).
 *
 * `XXXX-XXXX` from {@see ALPHABET}: no 0/O and 1/I/L, the characters a person
 * confuses on a phone screen or a printout, so 31^8 ≈ 8.5 · 10^11 codes per
 * brand and nobody types one wrong without the lookup saying so. The
 * hyphen is for the eye; {@see normalise()} accepts a code typed in any case,
 * with or without it, with spaces, or as the QR payload.
 *
 * The QR encodes `KVXP1.<code>` ({@see qrPayload()}). The prefix is what the
 * entrance app's prefix dispatch (ADR-0087 point 6) recognises, the way it
 * tells a `KVX1.` ticket token from anything else, so a pickup QR is never
 * mistaken for a ticket and a ticket never for a pickup. `1` is the payload's
 * version: a later change to what the QR carries is a new prefix, and old
 * printouts keep working beside it.
 *
 * Pure and stateless; {@see PickupCodes} draws and stores one.
 */
final class PickupCode
{
    /** No 0/O, no 1/I/L. */
    public const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Characters without the hyphen. */
    public const int LENGTH = 8;

    /** What the QR starts with; the entrance's dispatch key for a pickup scan. */
    public const string QR_PREFIX = 'KVXP1.';

    /**
     * What a typed or pasted code may carry that is not part of it: any
     * whitespace or separator (a non-breaking space included), any dash
     * (`\p{Pd}`: hyphen-minus, en and em dash, non-breaking hyphen ...), the
     * minus sign, the soft hyphen and the zero-width and byte-order marks.
     */
    private const string NOISE = '/[\s\p{Z}\p{Pd}\x{2212}\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u';

    /**
     * A fresh code in its canonical `XXXX-XXXX` form. Not checked for
     * uniqueness here — that is the brand's question, asked by `PickupCodes`.
     */
    public static function generate(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $characters = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $characters .= self::ALPHABET[random_int(0, $last)];
        }

        return self::format($characters);
    }

    /**
     * `ABCDEFGH` → `ABCD-EFGH`. The input must be eight valid characters.
     */
    public static function format(string $characters): string
    {
        return substr($characters, 0, 4).'-'.substr($characters, 4, 4);
    }

    /**
     * Whether this is a code in canonical form, exactly as stored.
     */
    public static function isCanonical(string $code): bool
    {
        return preg_match('/^['.self::ALPHABET.']{4}-['.self::ALPHABET.']{4}$/', $code) === 1;
    }

    /**
     * Whether a scanned string is a pickup QR, whatever follows the prefix.
     * The entrance's dispatch asks this before anything else.
     */
    public static function isScan(string $scanned): bool
    {
        return str_starts_with(mb_strtoupper((string) preg_replace('/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $scanned)), self::QR_PREFIX);
    }

    /**
     * What the QR of this code encodes.
     */
    public static function qrPayload(string $code): string
    {
        return self::QR_PREFIX.$code;
    }

    /**
     * The canonical code behind whatever a person typed or a scanner read:
     * the QR payload, lower case, spaces, a missing or doubled hyphen. Null
     * when it is not a complete code (too short, too long, or a character
     * outside the alphabet) — the lookup answers "no such order" for it
     * without asking the database.
     */
    public static function normalise(string $typedOrScanned): ?string
    {
        $characters = self::fragment($typedOrScanned);

        if (strlen($characters) !== self::LENGTH || preg_match('/^['.self::ALPHABET.']+$/', $characters) !== 1) {
            return null;
        }

        return self::format($characters);
    }

    /**
     * The typed input reduced to its code characters — prefix, whitespace and
     * every kind of dash dropped, upper-cased — for a search that accepts the
     * first half of a code as well. Nothing is validated.
     *
     * A code that was pasted from a mail, a chat or a document arrives with
     * whatever the program made of the hyphen: an en or em dash, a
     * non-breaking hyphen, a minus sign, a soft hyphen, and non-breaking or
     * zero-width spaces around it. None of those is part of a code.
     */
    public static function fragment(string $typedOrScanned): string
    {
        $text = mb_strtoupper((string) preg_replace(self::NOISE, '', $typedOrScanned));

        if (str_starts_with($text, self::QR_PREFIX)) {
            $text = substr($text, strlen(self::QR_PREFIX));
        }

        return $text;
    }
}
