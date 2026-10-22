<?php

declare(strict_types=1);

namespace Konventix\Resources\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\UnseatedTickets;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Snapshot gauges (ADR-0059, 0.24.2 E22). The unplaced-claims closure runs in
 * `metrics:snapshot`, outside any brand context, so the claim query drops the brand
 * scope and groups by brand itself.
 *
 * The unplaced-claims gauge is the number the operator watches instead of
 * a category-versus-quota validation Resources cannot perform (design §12):
 * a confirmed registration that cannot find a free place in its categories
 * stays `unplaced`, and this is where that shows.
 *
 * It carries `event` as well as `brand` (2026-09-10 batch amendment, ahead
 * of design §12b's quota decision): "eleven claims with no seat" tells an
 * operator nothing about which event is short of places, and once the
 * picker is open an unplaced claim means someone paid and cannot sit
 * down — a business signal, not a queue depth to average across every
 * event a brand runs. The event slug comes from this module's own
 * `resource_event_windows` projection (ADR-0004: never Event's models); a
 * claim whose window has not been projected, or carries no slug yet,
 * labels as `unknown` rather than dropping the row.
 *
 * The heartbeat has no row until `resources:expire-holds` has run once, so
 * an instance whose brands never switched Resources on emits no series and
 * KonventixResourceHoldSweepStale stays quiet there.
 */
final class ResourcesGauges implements Collector
{
    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('resources', fn (): array => [
            'resource_seat_claims_unplaced' => $this->unplacedClaims(),
            'resource_row_claims_without_row' => $this->rowClaimsWithoutRow(),
            'resource_row_holders_unpicked' => $this->rowHoldersUnpicked(),
            'resource_row_tickets_pending' => $this->rowTicketsPending(),
            'resource_row_tickets_overdue' => $this->rowTicketsOverdue(),
        ]);

        Prometheus::addGauge('Seat claims unplaced')
            ->name('resource_seat_claims_unplaced')
            ->label('brand')
            ->label('event')
            ->helpText('Seat claims whose registrant has not picked a place yet, by event.')
            ->value($snapshots->reader('resources', 'resource_seat_claims_unplaced'));

        Prometheus::addGauge('Row tickets without a row')
            ->name('resource_row_claims_without_row')
            ->label('brand')
            ->helpText('Row tickets paid or awaiting a deferred payment that hold no row.')
            ->value($snapshots->reader('resources', 'resource_row_claims_without_row'));

        Prometheus::addGauge('Row tickets without a seat')
            ->name('resource_row_holders_unpicked')
            ->label('brand')
            ->helpText('Tickets of row tickets without a seat, for events that have not ended.')
            ->value($snapshots->reader('resources', 'resource_row_holders_unpicked'));

        Prometheus::addGauge('Open row tickets')
            ->name('resource_row_tickets_pending')
            ->label('brand')
            ->label('reason')
            ->helpText('Row tickets held for a registration that waits for an approval or a payment, by reason.')
            ->value($snapshots->reader('resources', 'resource_row_tickets_pending'));

        Prometheus::addGauge('Overdue row ticket transfers')
            ->name('resource_row_tickets_overdue')
            ->label('brand')
            ->helpText('Row tickets whose bank transfer is past its due day; nothing cancels them automatically.')
            ->value($snapshots->reader('resources', 'resource_row_tickets_overdue'));

        Prometheus::addGauge('Hold sweep heartbeat')
            ->name('resource_hold_sweep_last_run_timestamp_seconds')
            ->helpText('When resources:expire-holds last finished a run.')
            ->value(function (): array {
                $at = ExpireResourceHolds::lastRunAt();

                return $at === null ? [] : [[(float) $at->getTimestamp(), []]];
            });
    }

    /**
     * Row claims the confirmation (or the deferral) reached that hold no row
     * (ADR-0090, design §6.4, R1): the hold ran out and every fitting row
     * was taken meanwhile, or the quota refused the seats of another one.
     * `KonventixRowTicketWithoutRow` fires on it; the organiser moves the row
     * ticket or refunds it.
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private function rowClaimsWithoutRow(): array
    {
        $slugs = Brand::query()->pluck('slug', 'id');

        $rows = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->rowClaims()
            ->where('state', ClaimState::Unplaced)
            ->whereNotNull('confirmed_at')
            ->selectRaw('brand_id, count(*) as without_row')
            ->groupBy('brand_id')
            ->get() as $row) {
            $rows[] = [
                (int) $row->getAttribute('without_row'),
                [(string) ($slugs[$row->brand_id] ?? BrandSlugs::UNKNOWN)],
            ];
        }

        return $rows;
    }

    /**
     * Tickets of row tickets without a seat (#614, D-RES-13): a live ticket of
     * a claim that holds its row and has no occupying booking bound to it —
     * `UnseatedTickets`' definition, the organiser's list and the reminders' —
     * for events whose window has not ended. Each ticket is counted once; the
     * claim join is one row per registration's row claim.
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private function rowHoldersUnpicked(): array
    {
        $slugs = Brand::query()->pluck('slug', 'id');
        $rows = [];

        foreach (UnseatedTickets::constrain(ResourceAdmission::withoutBrandScope()
            ->join('resource_claims as c', function (JoinClause $join): void {
                $join->on('c.brand_id', '=', 'resource_admissions.brand_id')
                    ->on('c.registration_id', '=', 'resource_admissions.registration_id');
            })
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'c.brand_id')->on('w.event_id', '=', 'c.event_id');
            })
            ->where('w.ends_at', '>', now())
            ->where('c.state', ClaimState::Placed->value)
            ->whereNull('c.amendment_id')
            ->whereNotNull('c.row_seats_min')
            ->whereNotNull('c.seat_row_id'))
            ->selectRaw('resource_admissions.brand_id as brand_id, count(*) as unpicked')
            ->groupBy('resource_admissions.brand_id')
            ->get() as $row) {
            $rows[] = [
                (int) $row->getAttribute('unpicked'),
                [(string) ($slugs[$row->getAttribute('brand_id')] ?? BrandSlugs::UNKNOWN)],
            ];
        }

        return $rows;
    }

    /**
     * The open row tickets of the organiser's pending list (#614, R8) by
     * reason, for events that have not ended: held without a clock for an
     * approval, an unpaid transfer, a payment at the entrance or an invoice.
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private function rowTicketsPending(): array
    {
        $slugs = Brand::query()->pluck('slug', 'id');
        $rows = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'resource_claims.brand_id')
                    ->on('w.event_id', '=', 'resource_claims.event_id');
            })
            ->where('w.ends_at', '>', now())
            ->whereNotNull('resource_claims.awaiting')
            ->where('resource_claims.state', '!=', ClaimState::Released->value)
            ->whereNull('resource_claims.amendment_id')
            ->selectRaw('resource_claims.brand_id as brand_id, resource_claims.awaiting as reason, count(*) as pending')
            ->groupBy('resource_claims.brand_id', 'resource_claims.awaiting')
            ->get() as $row) {
            $rows[] = [
                (int) $row->getAttribute('pending'),
                [
                    (string) ($slugs[$row->getAttribute('brand_id')] ?? BrandSlugs::UNKNOWN),
                    (string) $row->getAttribute('reason'),
                ],
            ];
        }

        return $rows;
    }

    /**
     * Bank transfers of row tickets past their due day on the brand's own
     * calendar (ADR-0071 point 7: a computed state), events not ended. One
     * grouped read by due day; the brand's today is compared here.
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private function rowTicketsOverdue(): array
    {
        $slugs = Brand::query()->pluck('slug', 'id');
        $zones = app(BrandTimezones::class);
        $overdue = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'resource_claims.brand_id')
                    ->on('w.event_id', '=', 'resource_claims.event_id');
            })
            ->where('w.ends_at', '>', now())
            ->where('resource_claims.awaiting', RowAwaiting::BankTransfer->value)
            ->whereNotNull('resource_claims.settlement_due_on')
            ->where('resource_claims.state', '!=', ClaimState::Released->value)
            ->whereNull('resource_claims.amendment_id')
            ->selectRaw('resource_claims.brand_id as brand_id, resource_claims.settlement_due_on as due_on, count(*) as transfers')
            ->groupBy('resource_claims.brand_id', 'resource_claims.settlement_due_on')
            ->get() as $row) {
            $brandId = (string) $row->getAttribute('brand_id');

            if (substr((string) $row->getAttribute('due_on'), 0, 10) < CarbonImmutable::now($zones->for($brandId))->toDateString()) {
                $overdue[$brandId] = ($overdue[$brandId] ?? 0) + (int) $row->getAttribute('transfers');
            }
        }

        $rows = [];

        foreach ($overdue as $brandId => $count) {
            $rows[] = [$count, [(string) ($slugs[$brandId] ?? BrandSlugs::UNKNOWN)]];
        }

        return $rows;
    }

    /**
     * @return list<array{0: int, 1: list<string>}>
     */
    private function unplacedClaims(): array
    {
        $slugs = Brand::query()->pluck('slug', 'id');
        $eventSlugs = ResourceEventWindow::withoutBrandScope()->pluck('slug', 'event_id');

        $rows = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->where('state', ClaimState::Unplaced)
            ->selectRaw('brand_id, event_id, count(*) as unplaced')
            ->groupBy('brand_id', 'event_id')
            ->get() as $row) {
            $rows[] = [
                (int) $row->getAttribute('unplaced'),
                [
                    (string) ($slugs[$row->brand_id] ?? BrandSlugs::UNKNOWN),
                    (string) ($eventSlugs[$row->event_id] ?? BrandSlugs::UNKNOWN),
                ],
            ];
        }

        return $rows;
    }
}
