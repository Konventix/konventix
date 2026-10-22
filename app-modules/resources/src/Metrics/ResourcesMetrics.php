<?php

declare(strict_types=1);

namespace Konventix\Resources\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Resources' entries in the metric catalogue (ADR-0059, design §9.6).
 *
 * Counters are incremented by the listeners in src/Listeners/Metrics on
 * this module's own events; gauges are answered by ResourcesGauges at
 * scrape time. Labels are bounded sets — the brand slug, an outcome and,
 * for the unplaced-claims gauge, the event slug — never a registration, a
 * user or a place (.ai/rules/observability.md).
 *
 * `refused` is a pick that lost the race for a place: the exclusion
 * constraint or a deadlock refused the hold and the registrant was told to
 * pick again. It is the one outcome that is not a booking state, which is
 * why it needs its own event (`ResourceBookingRefused`) rather than a row.
 *
 * Row-seat reminders (#614, D-RES-13): `resource_row_reminders_total{brand,
 * stage,outcome}` counts `RowSeatReminderSent`, the gauges
 * `resource_row_holders_unpicked{brand}`, `resource_row_tickets_pending{brand,
 * reason}` and `resource_row_tickets_overdue{brand}` are the numbers the
 * organiser's two lists show, answered at scrape time by `ResourcesGauges`.
 *
 * `resource_seat_claims_unplaced` carries `event` as well as `brand`
 * (2026-09-10 batch amendment, ahead of design §12b's quota decision): a
 * claim that is still unplaced once the picker has opened means someone
 * paid and cannot sit down, and an operator needs to know which event is
 * short, not only which brand — a brand-only count cannot answer that.
 */
final class ResourcesMetrics
{
    public const array BOOKING_OUTCOMES = ['held', 'confirmed', 'released', 'expired', 'refused'];

    public const array PLAN_SAVE_OUTCOMES = ['saved', 'conflict', 'invalid', 'stale'];

    /** Row tickets (ADR-0090, design §12): what became of a row, `RowHoldRecorded`'s outcomes. */
    public const array ROW_HOLD_OUTCOMES = ['held', 'confirmed', 'retaken', 'none_free', 'lost_race', 'deadlock', 'expired'];

    /** Row moves (ADR-0090, design §7.3, §12): who moved a row ticket, and what became of it — `RowClaimMoved`'s outcomes. */
    public const array ROW_MOVE_OUTCOMES = ['moved', 'refused', 'busy', 'lost_race', 'quota_refused', 'deadlock'];

    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition('resource_bookings_total', MetricKind::Counter, 'Bookings by outcome: held, confirmed, released, expired, refused.', ['brand', 'outcome']),
            // #292 §9: the per-ticket half of the same story — a booking that
            // names an admission, confirmed (placed) or released (given up,
            // moved, revoked). Refusals stay on resource_bookings_total.
            new MetricDefinition('resource_admission_seats_total', MetricKind::Counter, 'Seats bound to a ticket, by outcome: placed, released.', ['brand', 'outcome']),
            new MetricDefinition('resource_plan_saves_total', MetricKind::Counter, 'Plan saves by outcome: saved, conflict, invalid, stale.', ['brand', 'outcome']),
            new MetricDefinition('resource_seat_claims_unplaced', MetricKind::Gauge, 'Seat claims whose registrant has not picked a place yet, by event.', ['brand', 'event']),
            new MetricDefinition('resource_hold_sweep_last_run_timestamp_seconds', MetricKind::Gauge, 'When resources:expire-holds last finished a run.'),
            // ADR-0090 §12: the row a row ticket books at checkout, from hold
            // to confirmation, and the confirmed row tickets left without one.
            new MetricDefinition('resource_row_holds_total', MetricKind::Counter, 'Row ticket rows by outcome: held, confirmed, retaken, none_free, lost_race, deadlock, expired.', ['brand', 'outcome']),
            new MetricDefinition('resource_row_claims_without_row', MetricKind::Gauge, 'Row tickets paid or awaiting a deferred payment that hold no row.', ['brand']),
            // D-RES-13 (#614): the reminders that get everybody seated, and the
            // two lists the organiser works through.
            new MetricDefinition('resource_row_reminders_total', MetricKind::Counter, 'Row-seat reminders by stage (7d, 1d) and outcome: sent, refused (no address), failed (retried on the next tick).', ['brand', 'stage', 'outcome']),
            new MetricDefinition('resource_row_holders_unpicked', MetricKind::Gauge, 'Tickets of row tickets without a seat, for events that have not ended.', ['brand']),
            new MetricDefinition('resource_row_tickets_pending', MetricKind::Gauge, 'Row tickets held for a registration that waits for an approval or a payment, by reason (approval, bank_transfer, on_site, invoice); events that have not ended.', ['brand', 'reason']),
            new MetricDefinition('resource_row_tickets_overdue', MetricKind::Gauge, 'Row tickets whose bank transfer is past its due day; nothing cancels them automatically.', ['brand']),
            // ADR-0090 §12, #613: the buyer's switch and the organiser's move.
            new MetricDefinition('resource_row_moves_total', MetricKind::Counter, 'Row ticket moves by actor (registrant, operator) and outcome: moved, refused, busy, lost_race, quota_refused, deadlock.', ['brand', 'actor', 'outcome']),
        ];
    }
}
