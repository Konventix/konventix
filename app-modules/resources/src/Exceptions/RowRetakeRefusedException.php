<?php

declare(strict_types=1);

namespace Konventix\Resources\Exceptions;

use RuntimeException;

/**
 * Internal to `ConfirmRowClaim` (ADR-0090, design §6.4): the quota could not
 * take the seats of the row a confirmation found instead of the expired one
 * (`SeatUnitLedger` answered `ok: false`). Thrown inside the re-take's
 * savepoint so the places it held roll back with it, and caught there — the
 * claim stays without a row.
 */
final class RowRetakeRefusedException extends RuntimeException {}
