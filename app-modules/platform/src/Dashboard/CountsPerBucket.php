<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Rows per bucket of a dashboard period, in the period's zone (step-5 Task
 * 5): the bucket SQL Messaging's mails-sent card wrote first, with the
 * timestamp column as a parameter. The caller narrows `$rows` to one brand;
 * `$column` is a code constant of the caller, never request input. Columns
 * are zone-less timestamps holding UTC, hence `AT TIME ZONE 'UTC'` first.
 */
final class CountsPerBucket
{
    /**
     * @param  Builder<covariant Model>  $rows
     * @return array<string, int> bucket start (Y-m-d) => rows
     */
    public static function of(Builder $rows, string $column, DashboardPeriod $period): array
    {
        $qualified = $rows->getModel()->qualifyColumn($column);

        $found = (clone $rows)
            ->where($qualified, '>=', $period->start->utc())
            ->where($qualified, '<', $period->end->utc())
            ->toBase()
            ->selectRaw(
                "to_char(date_trunc(?, ({$qualified} AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as bucket, count(*) as total", // @phpstan-ignore argument.type (the column is a code constant of the caller)
                [$period->bucket, $period->timezone],
            )
            ->groupBy('bucket')
            ->get();

        $counts = [];

        foreach ($found as $row) {
            $counts[(string) $row->bucket] = (int) $row->total;
        }

        ksort($counts);

        return $counts;
    }
}
