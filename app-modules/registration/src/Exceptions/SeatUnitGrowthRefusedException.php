<?php

declare(strict_types=1);

namespace Konventix\Registration\Exceptions;

use RuntimeException;

/**
 * A quota refused a seat-unit growth (#611): thrown inside
 * `Actions\AdjustRegistrationSeatUnits`' savepoint so the UPDATEs already
 * made roll back, and caught there — it never leaves the Action, whose
 * answer is `SeatUnitAdjustment::refused('quota_exhausted')`.
 */
final class SeatUnitGrowthRefusedException extends RuntimeException {}
