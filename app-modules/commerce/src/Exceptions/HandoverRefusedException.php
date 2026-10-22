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
 *
 * `reason` is the same refusal as a code (the values of Platform's
 * `Fulfillment\PickupHandoverRefusal`), for a caller that speaks its own
 * language: the entrance app reads it through `PickupHandover` (ADR-0087
 * point 6), the console shows the message.
 */
final class HandoverRefusedException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function orderNotPaid(): self
    {
        return new self('not_paid', __('Only a paid order can be prepared or handed over.'));
    }

    public static function nothingToHandOver(): self
    {
        return new self('nothing_left', __('This line has nothing to prepare or hand over.'));
    }

    public static function alreadyHandedOver(): self
    {
        return new self('already_handed_over', __('This line has already been handed over.'));
    }

    public static function noLines(): self
    {
        return new self('no_lines', __('Choose at least one line and how many to hand over.'));
    }

    public static function notOfOrder(): self
    {
        return new self('not_of_order', __('A chosen line does not belong to this order.'));
    }

    public static function tooMany(string $label, int $left): self
    {
        return new self('too_many', __('Only :count of “:item” are left to hand over.', ['count' => $left, 'item' => $label]));
    }

    public static function ageNotConfirmed(int $age): self
    {
        return new self('age_not_confirmed', __('Confirm that the person collecting is at least :age years old.', ['age' => $age]));
    }

    /**
     * A line moved since the caller looked at it (ADR-0087 point 6): another
     * handover went through first — a second device, or this request's own
     * earlier try whose answer was lost. Nothing was written; the caller
     * shows the order as it now stands.
     */
    public static function changedMeanwhile(): self
    {
        return new self('changed', __('This order changed in the meantime. Check what is left and hand over again.'));
    }
}
