<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * An Action's refusal the console can answer in words: an offer that is no
 * longer open to confirm or decline, or a cancelled shift that cannot be
 * published or edited.
 *
 * The controllers pre-check both outside the lock, so this is what reaches
 * them when a concurrent change wins between the pre-check and the Action's
 * lock. `$reason` is one of the `REASON_*` constants, so the controller maps
 * it to the same form error the pre-check gives rather than a 500.
 */
final class StaffingRefused extends RuntimeException
{
    public const string REASON_NOT_OPEN = 'not_open';

    public const string REASON_CANCELLED = 'cancelled';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * @param  string  $state  the assignment's current state
     * @param  string  $verb  what was attempted, e.g. `confirmed`
     */
    public static function notOpen(string $assignmentId, string $state, string $verb): self
    {
        return new self(sprintf('Assignment [%s] is %s and cannot be %s.', $assignmentId, $state, $verb), self::REASON_NOT_OPEN);
    }

    /**
     * @param  string  $verb  what was attempted, e.g. `published`
     */
    public static function cancelled(string $shiftId, string $verb): self
    {
        return new self(sprintf('Shift [%s] is cancelled and cannot be %s.', $shiftId, $verb), self::REASON_CANCELLED);
    }
}
