<?php

declare(strict_types=1);

namespace Konventix\Messaging\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Dashboard\DashboardPeriod;

/**
 * Mails sent per bucket for one brand (#504): one aggregate over the
 * `(brand_id, channel, sent_at)` index. `sent_at` holds a UTC wall clock,
 * so it is read as UTC, turned into the period's zone and truncated to the
 * bucket there — a mail at 23:30 local counts on its local day. The unit
 * and the zone are bound, never interpolated. Answers the non-empty buckets
 * as `['YYYY-MM-DD' => count]`; the card fills the gaps with zeros.
 */
final class MailsSentPerBucket
{
    /**
     * @param  Builder<MessageRecord>  $sent  MailsSentQuery's builder, already authorised
     * @return array<string, int>
     */
    public function forBrand(Builder $sent, string $brandId, DashboardPeriod $period): array
    {
        $rows = (clone $sent)
            ->where('brand_id', $brandId)
            ->where('sent_at', '>=', $period->start->utc())
            ->where('sent_at', '<', $period->end->utc())
            ->toBase()
            ->selectRaw(
                "to_char(date_trunc(?, (sent_at AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as bucket, count(*) as total",
                [$period->bucket, $period->timezone],
            )
            ->groupBy('bucket')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->bucket] = (int) $row->total;
        }

        return $counts;
    }
}
