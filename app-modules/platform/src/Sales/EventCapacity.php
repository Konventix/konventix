<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * How full an event is, for a surface that is not Registration's own (D-EVT-16,
 * #623): the `event-hero` block's capacity bar asks it, and Event never
 * imports Registration to do so (ADR-0004). Platform owns the contract and
 * the default; Registration binds the one implementation, which answers with
 * the figures of the `ticket-stats` block's event-wide sum
 * (`PublicTicketStats`: seats sold against the seats the quotas can sell, so a
 * row ticket counts its row's seats, D-REG-28) — so both blocks always agree.
 * Scalars only across the boundary.
 *
 * `forEvent()` answers null when there is nothing honest to show: the event
 * is not listed publicly (`EventSummary::listedPublicly()`, a draft's sales
 * never reach a public page), it has no registration types, or it has no
 * ceiling (a type that grants an admission or a seat and draws on no quota, or
 * a total of zero; a type that grants neither occupies nothing and is left out
 * of the figures, D-REG-33).
 *
 * The default binding (`NoEventCapacity`) answers null for every event, so an
 * instance without Registration shows no bar — it fails closed.
 */
interface EventCapacity
{
    public function forEvent(string $brandId, string $eventId): ?EventCapacityFigures;
}
