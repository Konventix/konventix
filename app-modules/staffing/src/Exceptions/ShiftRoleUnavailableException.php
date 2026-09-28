<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * Thrown when a shift role cannot be claimed. Named causes because a
 * volunteer told "you cannot sign up" deserves to know whether the shift is
 * full, unpublished, cancelled, or already theirs.
 *
 * `$reason` carries the cause as one of the `REASON_*` constants, so the
 * console can answer with its own sentence without parsing the message.
 */
final class ShiftRoleUnavailableException extends RuntimeException
{
    public const string REASON_NOT_PUBLISHED = 'not_published';

    public const string REASON_FULL = 'full';

    public const string REASON_ALREADY_SIGNED_UP = 'already_signed_up';

    public const string REASON_CANCELLED = 'cancelled';

    public const string REASON_ALREADY_ON_SHIFT = 'already_on_shift';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function notPublished(string $shiftId): self
    {
        return new self(sprintf('Shift [%s] is not published; nobody can sign up for it yet.', $shiftId), self::REASON_NOT_PUBLISHED);
    }

    public static function full(string $shiftRoleId, int $required): self
    {
        return new self(sprintf('Shift role [%s] already has its %d person(s).', $shiftRoleId, $required), self::REASON_FULL);
    }

    public static function alreadySignedUp(string $shiftRoleId, string $userId): self
    {
        return new self(sprintf('User [%s] is already signed up for shift role [%s].', $userId, $shiftRoleId), self::REASON_ALREADY_SIGNED_UP);
    }

    public static function cancelled(string $shiftId): self
    {
        return new self(sprintf('Shift [%s] is cancelled; nobody can be placed on it.', $shiftId), self::REASON_CANCELLED);
    }

    public static function alreadyOnShift(string $shiftId, string $userId): self
    {
        return new self(sprintf('User [%s] already holds a slot on shift [%s].', $userId, $shiftId), self::REASON_ALREADY_ON_SHIFT);
    }
}
