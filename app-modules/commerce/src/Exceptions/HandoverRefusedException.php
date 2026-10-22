<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * A line of a pickup order cannot move on (D-COM-24, ADR-0087 point 4):
 * the order is not paid, the line has nothing to hand over, more units were
 * asked for than are left, or an age-restricted line was handed over without
 * the age confirmation (D-COM-33). Thrown by `MarkLinePrepared` and
 * `HandOverLines` before anything is written; the message is the person's at
 * the pickup point, in the request's language.
 */
final class HandoverRefusedException extends RuntimeException
{
    public static function orderNotPaid(): self
    {
        return new self(__('Only a paid order can be prepared or handed over.'));
    }

    public static function nothingToHandOver(): self
    {
        return new self(__('This line has nothing to prepare or hand over.'));
    }

    public static function alreadyHandedOver(): self
    {
        return new self(__('This line has already been handed over.'));
    }

    public static function noLines(): self
    {
        return new self(__('Choose at least one line and how many to hand over.'));
    }

    public static function notOfOrder(): self
    {
        return new self(__('A chosen line does not belong to this order.'));
    }

    public static function tooMany(string $label, int $left): self
    {
        return new self(__('Only :count of “:item” are left to hand over.', ['count' => $left, 'item' => $label]));
    }

    public static function ageNotConfirmed(int $age): self
    {
        return new self(__('Confirm that the person collecting is at least :age years old.', ['age' => $age]));
    }
}
