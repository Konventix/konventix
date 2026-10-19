<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Throwable;

/**
 * The vocabulary of a seat pick and the one question every writer of
 * `resource_bookings` asks when a statement fails: was this a lost race?
 *
 * `ACTOR_*` say in which mode a pick runs (the registrant choosing for their
 * own claim, an operator choosing on their behalf); the mode selects business
 * rules, authority comes from the actor (R16). `REASON_REPICKED` is the
 * release reason when a pick replaces the claim's earlier places.
 *
 * `isRaceFailure()` is true for the two SQLSTATEs a lost race produces,
 * `23P01` (the exclusion constraint of ADR-0020) and `40P01` (a lock cycle
 * between two pickers), and for any driver message that names the constraint
 * `resource_bookings_no_overlap`.
 */
final class SeatRace
{
    public const string ACTOR_REGISTRANT = 'registrant';

    public const string ACTOR_OPERATOR = 'operator';

    public const string REASON_REPICKED = 'repicked';

    public static function isRaceFailure(Throwable $exception): bool
    {
        $code = (string) $exception->getCode();

        return $code === '23P01'
            || $code === '40P01'
            || str_contains($exception->getMessage(), 'resource_bookings_no_overlap');
    }
}
