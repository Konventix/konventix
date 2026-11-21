<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

/**
 * How a ticket's collector number reads (#824): "SX32 · Nr. 0042" — the
 * event's short name as the ticket shows it (its slug, upper-cased), then the
 * number zero-padded to four digits (more once past 9999). The ticket page,
 * the PDF and the API all word it here, so they cannot disagree. Null for a
 * ticket that has no number (one issued before the column, or by an older
 * process during a deploy): nothing is printed rather than a gap.
 */
final class TicketSerial
{
    public static function number(int $serial): string
    {
        return str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
    }

    public static function label(?int $serial, ?string $eventSlug): ?string
    {
        if ($serial === null) {
            return null;
        }

        $number = __('No. :number', ['number' => self::number($serial)]);

        return $eventSlug === null || $eventSlug === ''
            ? $number
            : mb_strtoupper($eventSlug).' · '.$number;
    }
}
