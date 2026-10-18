<?php

declare(strict_types=1);

namespace Konventix\Registration\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Registration\Models\Registration;

/**
 * Confirmed tickets per bucket for one brand (#514): one aggregate over the
 * `(brand_id, confirmed_at)` index. Units, not rows — a registration of
 * three tickets is three tickets, and one reduced in place counts what is
 * left. `confirmed_at` holds a UTC wall clock, so it is read as UTC, turned
 * into the period's zone and truncated to the bucket there — a ticket
 * confirmed at 23:30 local counts on its local day. Unit and zone are bound,
 * never interpolated. Answers the non-empty buckets as
 * `['YYYY-MM-DD' => units]`; the card fills the gaps with zeros.
 */
final class ConfirmedTicketsPerBucket
{
    /**
     * @param  Builder<Registration>  $confirmed  ConfirmedTicketsQuery's builder, already authorised
     * @return array<string, int>
     */
    public function forBrand(Builder $confirmed, string $brandId, DashboardPeriod $period): array
    {
        $rows = (clone $confirmed)
            ->forBrand($brandId)
            ->where('confirmed_at', '>=', $period->start->utc())
            ->where('confirmed_at', '<', $period->end->utc())
            ->toBase()
            ->selectRaw(
                "to_char(date_trunc(?, (confirmed_at AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as bucket, sum(quantity) as total",
                [$period->bucket, $period->timezone],
            )
            ->groupBy('bucket')
            ->get();

        $units = [];

        foreach ($rows as $row) {
            $units[(string) $row->bucket] = (int) $row->total;
        }

        return $units;
    }
}
