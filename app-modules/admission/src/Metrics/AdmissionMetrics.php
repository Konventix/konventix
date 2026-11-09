<?php

declare(strict_types=1);

namespace Konventix\Admission\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Admission's entries in the metric catalogue (ADR-0059, design doc §9).
 * `admission_tokens_superseded_total` is incremented by
 * `Listeners\Metrics\RecordAdmissionTokenMetrics`;
 * `admission_tickets_rendered_total` is incremented by
 * `Http\Middleware\RecordTicketRenderMetrics` on the two ticket-PDF routes
 * — an HTTP-triggered fact, not a domain-state change, so it has no
 * listener. Both live on the `konventix-sale` dashboard's "Tickets and
 * calendars" row alongside Event's `event_calendar_downloads_total`.
 */
final class AdmissionMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition(
                'admission_tokens_superseded_total',
                MetricKind::Counter,
                "Scans refused because the presented token's nonce no longer matches the admission's current one.",
                ['brand'],
            ),

            // Task 33 (design §9): one increment per admission page a
            // ticket route actually served, recorded by
            // Http\Middleware\RecordTicketRenderMetrics.
            new MetricDefinition(
                'admission_tickets_rendered_total',
                MetricKind::Counter,
                'Ticket PDF pages rendered and served.',
                ['brand'],
            ),
            // #292 §9: how tickets change hands — claimed through a link,
            // assigned by the buyer or at the desk, taken back.
            new MetricDefinition(
                'admission_holder_changes_total',
                MetricKind::Counter,
                'Holder changes on admissions, by how they happened.',
                ['brand', 'outcome'],
            ),
            // #292 §9: invitations issued, mailed or not, withdrawn. A
            // `send_failed` that outruns `sent` is the alert.
            new MetricDefinition(
                'admission_claim_invites_total',
                MetricKind::Counter,
                'Claim-link invitations by outcome.',
                ['brand', 'outcome'],
            ),
            // D-HUB-01: who got into the live hub and how access ended.
            // `admitted` from ParticipantAdmitted, the rest are
            // HubAccessEndReason's values off ParticipantHubAccessEnded;
            // recorded by Listeners\Metrics\RecordPresenceMetrics.
            new MetricDefinition(
                'admission_hub_access_total',
                MetricKind::Counter,
                'Live-hub admissions and access endings, by outcome.',
                ['brand', 'outcome'],
            ),
            // #329, attendee-list design §3.1: check-ins written from the
            // operator console. `in`/`out` for an accepted row, `refused`
            // for one the shared core rejected with the door's reason;
            // recorded by Listeners\Metrics\RecordConsoleCheckInMetrics off
            // ConsoleCheckInRecorded. A console desk carrying the door is
            // the shape of broken scanners, worth seeing on the sale day.
            new MetricDefinition(
                'admission_console_check_ins_total',
                MetricKind::Counter,
                'Check-ins and check-outs written from the operator console, by outcome.',
                ['brand', 'outcome'],
            ),
            // #328 / D-ENT-06: door check-ins undone within five minutes.
            // Recorded by Listeners\Metrics\RecordCheckInCancelledMetrics off
            // AdmissionCheckInCancelled. A rising count at one gate is a
            // scanner reading the wrong thing or staff scanning twice.
            new MetricDefinition(
                'admission_check_ins_cancelled_total',
                MetricKind::Counter,
                'Door check-ins undone by the device that made them.',
                ['brand'],
            ),
            // D-ADM-08, ADR-0085: tickets locked by another module and how
            // their locks ended — `locked`, then `released`, `revoked` or
            // `refused` (AdmissionUnlockReason). Recorded by
            // Listeners\Metrics\RecordLockMetrics.
            new MetricDefinition(
                'admission_ticket_locks_total',
                MetricKind::Counter,
                'Ticket locks written for another module, and how they ended, by outcome.',
                ['brand', 'outcome'],
            ),

            // #655, label printing: how label jobs end. `printed` and `failed`
            // are counted when the station's ack or fail changes the job, once
            // per job (Actions\AcknowledgeLabelJob, FailLabelJob). Expired jobs
            // are the gauge's business: they were never fetched in time.
            new MetricDefinition(
                'admission_label_jobs_total',
                MetricKind::Counter,
                'Label print jobs the station reported on, by outcome (printed, failed).',
                ['brand', 'outcome'],
            ),
            // #655, label-station#3: the labels waiting for a station right
            // now, and the stations among them that are not printing. Snapshot
            // gauges by `Metrics\AdmissionGauges`.
            new MetricDefinition(
                'admission_label_jobs_open',
                MetricKind::Gauge,
                'Label jobs waiting for a station (pending or fetched, not yet expired).',
                ['brand'],
            ),
            new MetricDefinition(
                'admission_label_stations_stalled',
                MetricKind::Gauge,
                'Active label stations with open jobs that are not printing them, by reason (printer_stopped, not_seen).',
                ['brand', 'reason'],
            ),

            // #759, D-BDG-25: badges handed out, by what (`label`, `a6`), the
            // way (`entrance`, `console`, `batch`, `download`) and whether it
            // repeats an earlier one of the same medium. Recorded by
            // Support\RecordBadgeIssuance for every ledger line.
            new MetricDefinition(
                'admission_badges_issued_total',
                MetricKind::Counter,
                'Badges issued, by medium, route and whether they repeat an earlier one of the same medium.',
                ['brand', 'medium', 'route', 'reprint'],
            ),
        ];
    }
}
