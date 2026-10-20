<?php

declare(strict_types=1);

namespace Konventix\Commerce\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Dashboard\DashboardPeriod;

/**
 * One brand's revenue figures for the dashboard (step-5 §6, R71): per
 * currency, paid and refunded cents per bucket of the period (in the
 * period's zone) and the deferred money still open today. Every row comes
 * from a builder a Query authorized and narrowed (`RevenueQuery`,
 * `RefundedRevenueQuery`, `OpenDeferredRevenueQuery`, #560); this class only
 * cuts it to one brand and the period. Sums in cents so no float ever
 * touches money.
 */
final class RevenuePerBucket
{
    /**
     * @param  Builder<Payment>  $succeeded  RevenueQuery's builder
     * @param  Builder<CreditNote>  $refunds  RefundedRevenueQuery's builder
     * @param  Builder<Payment>  $openDeferred  OpenDeferredRevenueQuery's builder
     * @return array<string, array{paid: array<string, int>, refunded: array<string, int>, open: int}>
     */
    public function forBrand(Builder $succeeded, Builder $refunds, Builder $openDeferred, string $brandId, DashboardPeriod $period): array
    {
        $figures = [];

        $paid = (clone $succeeded)
            ->where('payments.brand_id', $brandId)
            ->where('payments.received_at', '>=', $period->start->utc())
            ->where('payments.received_at', '<', $period->end->utc())
            ->toBase()
            ->selectRaw("payments.currency as currency, to_char(date_trunc(?, (payments.received_at AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as bucket, round(sum(payments.amount) * 100)::bigint as cents", [$period->bucket, $period->timezone])
            ->groupBy('currency', 'bucket')
            ->get();

        foreach ($paid as $row) {
            $figures[(string) $row->currency]['paid'][(string) $row->bucket] = (int) $row->cents;
        }

        $refunded = (clone $refunds)
            ->where('credit_notes.brand_id', $brandId)
            ->where('credit_notes.issued_on', '>=', $period->start->utc())
            ->where('credit_notes.issued_on', '<', $period->end->utc())
            ->toBase()
            ->selectRaw("currency, to_char(date_trunc(?, (issued_on AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as bucket, round(sum(abs(total_gross)) * 100)::bigint as cents", [$period->bucket, $period->timezone])
            ->groupBy('currency', 'bucket')
            ->get();

        foreach ($refunded as $row) {
            $figures[(string) $row->currency]['refunded'][(string) $row->bucket] = (int) $row->cents;
        }

        $open = (clone $openDeferred)
            ->where('payments.brand_id', $brandId)
            ->toBase()
            ->selectRaw('payments.currency as currency, round(sum(payments.amount) * 100)::bigint as cents')
            ->groupBy('currency')
            ->get();

        foreach ($open as $row) {
            $figures[(string) $row->currency]['open'] = (int) $row->cents;
        }

        foreach ($figures as $currency => $values) {
            $figures[$currency] = ['paid' => $values['paid'] ?? [], 'refunded' => $values['refunded'] ?? [], 'open' => $values['open'] ?? 0];
        }

        ksort($figures);

        return $figures;
    }
}
