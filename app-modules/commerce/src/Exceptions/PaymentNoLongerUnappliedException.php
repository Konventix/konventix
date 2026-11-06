<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * An unapplied refund found, under the payment lock and before any provider
 * call, that the money is no longer unapplied. Nothing moved (#743: the
 * token's reserved room is given back).
 */
final class PaymentNoLongerUnappliedException extends RuntimeException {}
