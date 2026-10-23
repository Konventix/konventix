<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

/**
 * One person a row-seat reminder goes to (#614): what they are reminded of on
 * one row claim. `ticketIds` are the tickets they hold that have no seat in the
 * row (the first opens their picker), `notHandedOut` the registration's
 * tickets without a holder, which only the buyer is told about. Somebody who is
 * both has both, and gets one mail.
 */
final readonly class RowReminderRecipient
{
    /**
     * @param  list<string>  $ticketIds
     */
    public function __construct(
        public string $userId,
        public array $ticketIds,
        public int $notHandedOut,
    ) {}

    public function firstTicketId(): ?string
    {
        return $this->ticketIds[0] ?? null;
    }
}
