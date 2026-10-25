<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Event\Models\Event;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Registration\Models\Registration;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;

/**
 * What the ticketing slice reads from the slices before it, by the fixed
 * names of the brief's "Interfaces between slices": the floor slice's seat
 * category "Sitzplatz", its rows "Reihe A1" … on the event's plan and its
 * pickup station "Abholung" (as Commerce projects it), and the admission
 * slice's named holders (Platform's `TicketHolding`). Each answer may be
 * "absent": the caller then skips that part with a note instead of
 * creating the prerequisite itself, which would duplicate it once both
 * slices are merged.
 */
final class TicketingPrerequisites
{
    public function __construct(
        private readonly PickupPoints $pickupPoints,
        private readonly TicketHolding $ticketHolding,
    ) {}

    /** The floor slice's seat category of the event, or null. */
    public function seatCategory(Event $event): ?ResourceType
    {
        return ResourceType::query()
            ->where('event_id', $event->getKey())
            ->where('name', TicketingNames::FLOOR_SEAT_CATEGORY)
            ->first();
    }

    /** A row of the event's plans by its label ("Reihe B1"), or null. */
    public function row(Event $event, string $label): ?SeatRow
    {
        return SeatRow::query()
            ->whereIn('plan_id', Plan::query()->where('event_id', $event->getKey())->select('id'))
            ->where('label', $label)
            ->first();
    }

    /** The row a row ticket's registration holds, or null. */
    public function rowClaim(Registration $registration): ?ResourceClaim
    {
        return ResourceClaim::query()
            ->where('registration_id', $registration->getKey())
            ->whereNotNull('seat_row_id')
            ->first();
    }

    /** Whether the event has its one pickup point, as Commerce resolves it (D-COM-25). */
    public function hasPickupPoint(Event $event): bool
    {
        return $this->pickupPoints->forEvent((string) $event->brand_id, (string) $event->getKey())->isResolved();
    }

    /** Whether the account holds a ticket of the event in its own name (ADR-0085). */
    public function holdsTicket(string $userId, Event $event): bool
    {
        return $this->ticketHolding->holds($userId, (string) $event->getKey());
    }
}
