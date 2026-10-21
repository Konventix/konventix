<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

/**
 * How late a bank transfer for goods collected at an event may be due
 * (D-COM-35, #597): the calendar day before the event's first day, read on
 * the event's own clock. `lastDueDay` is that day (`Y-m-d`), or null when
 * Commerce does not know when the event starts — no limit can be promised
 * then, so no transfer is offered (`PickupTransferLimits::allowsTransfer()`).
 */
final readonly class PickupTransferLimit
{
    public function __construct(public ?string $lastDueDay) {}

    /**
     * The earlier of two limits: a cart naming two events (refused at the
     * checkout anyway) is held to the stricter one, and an unknown start
     * wins over every known one.
     */
    public function stricterOf(self $other): self
    {
        if ($this->lastDueDay === null || $other->lastDueDay === null) {
            return new self(null);
        }

        return $this->lastDueDay <= $other->lastDueDay ? $this : $other;
    }
}
