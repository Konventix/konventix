<?php

declare(strict_types=1);

namespace Konventix\Resources\Exceptions;

use RuntimeException;

/**
 * Internal to `MoveRowClaim` (ADR-0090 point 6, design §7.3 step 5): the
 * quota could not take the target row's seats (`SeatUnitLedger` answered
 * `ok: false`). Thrown inside the move's transaction so the release and the
 * new places roll back with it, and answered by the Action as "the quota has
 * no seats left for a larger row".
 */
final class RowMoveQuotaRefusedException extends RuntimeException {}
