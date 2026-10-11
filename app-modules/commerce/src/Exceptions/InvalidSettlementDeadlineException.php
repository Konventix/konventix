<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * `ExtendSettlementDeadline`'s refusal of the date itself (not a calendar
 * day, or in the past). Its own class so the console can put the message on
 * the `dueOn` field by type rather than by matching the translated text.
 */
final class InvalidSettlementDeadlineException extends RuntimeException {}
