<?php

declare(strict_types=1);

namespace Konventix\Platform\Seating;

/**
 * What `SeatUnitLedger::adjust()` did (ADR-0090). `ok` is the only thing a
 * caller must read: false means nothing was written and the change must not
 * happen. `previousUnits` and `seatUnits` are the registration's units
 * before and after (both null on a refusal); `refusal` says why, as one of
 * the constants below; `replayed` marks a `changeId` that had already been
 * applied, answered from its receipt without writing again.
 */
final readonly class SeatUnitAdjustment
{
    /** Nobody binds the ledger: the default refuses every adjustment. */
    public const string REFUSED_UNAVAILABLE = 'unavailable';

    /** The brand has no such registration. */
    public const string REFUSED_UNKNOWN_REGISTRATION = 'unknown_registration';

    /** The registration no longer holds units (cancelled or rejected). */
    public const string REFUSED_NOT_HOLDING = 'not_holding';

    /** A seat count below one. */
    public const string REFUSED_INVALID_UNITS = 'invalid_units';

    /** A quota of the type cannot take the growth. */
    public const string REFUSED_QUOTA_EXHAUSTED = 'quota_exhausted';

    public function __construct(
        public bool $ok,
        public ?int $previousUnits,
        public ?int $seatUnits,
        public ?string $refusal = null,
        public bool $replayed = false,
    ) {}

    public static function applied(int $previousUnits, int $seatUnits, bool $replayed = false): self
    {
        return new self(ok: true, previousUnits: $previousUnits, seatUnits: $seatUnits, replayed: $replayed);
    }

    public static function refused(string $refusal): self
    {
        return new self(ok: false, previousUnits: null, seatUnits: null, refusal: $refusal);
    }
}
