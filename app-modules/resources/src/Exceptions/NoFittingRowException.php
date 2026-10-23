<?php

declare(strict_types=1);

namespace Konventix\Resources\Exceptions;

use RuntimeException;

/**
 * Internal to the row hold (ADR-0090): no fitting empty row could be taken.
 * Thrown inside `HoldRowForRegistration`'s savepoint so the claim it created
 * rolls back with it, and caught there — `RowSeating::holdRow()` answers
 * null, never this.
 */
final class NoFittingRowException extends RuntimeException {}
