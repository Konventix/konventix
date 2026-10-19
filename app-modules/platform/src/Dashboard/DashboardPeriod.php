<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;

/**
 * The one period every dashboard card reads (console dashboards, #503;
 * spec "Page"): built from the query string, validated and capped here so
 * no module parses dates of its own.
 *
 * `?period=30d` (default), `90d`, `12m`, or `custom` with `from`/`to` as
 * calendar days (`YYYY-MM-DD`) in the dashboard's zone. A preset of N days
 * ends today; `12m` starts a year minus a day before today. `start` is the
 * first day's midnight and `end` the midnight after the last day
 * (exclusive), both in `$timezone` — a query compares them with `->utc()`,
 * because the columns hold UTC wall clocks. Days are cut at the zone's own
 * midnight, so a mail sent at 23:30 local lands on its local day.
 *
 * Buckets are days up to 90 days and ISO weeks (Monday, the same start
 * Postgres' `date_trunc('week', …)` uses) beyond. A custom range longer
 * than 24 months is capped (its start moves to the end minus 24 months),
 * and a `to` after today is clamped to today. Anything that does not read
 * — an unknown preset, a reversed range, a day that does not exist —
 * falls back to `30d` rather than answering an error: the period is a
 * view setting in a shareable link, not a form.
 */
final readonly class DashboardPeriod
{
    public const string BUCKET_DAY = 'day';

    public const string BUCKET_WEEK = 'week';

    public const string DEFAULT_PRESET = '30d';

    public const int MAX_DAY_BUCKETS = 90;

    public const int MAX_MONTHS = 24;

    private function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $bucket,
        public string $timezone,
        public string $key,
        public string $preset,
        public string $from,
        public string $to,
    ) {}

    public static function fromRequest(Request $request, string $timezone): self
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return match ($request->string('period')->toString()) {
            '90d' => self::span('90d', '90d', $today->subDays(89), $today, $timezone),
            '12m' => self::span('12m', '12m', $today->subYear()->addDay(), $today, $timezone),
            'custom' => self::custom($request, $today, $timezone) ?? self::lastThirtyDays($today, $timezone),
            default => self::lastThirtyDays($today, $timezone),
        };
    }

    public function key(): string
    {
        return $this->key;
    }

    /**
     * The start of every bucket, in the period's zone. A week bucket starts
     * on the Monday on or before the period's first day.
     *
     * @return list<CarbonImmutable>
     */
    public function buckets(): array
    {
        $cursor = $this->bucket === self::BUCKET_WEEK
            ? $this->start->startOfWeek(CarbonInterface::MONDAY)
            : $this->start;
        $buckets = [];

        while ($cursor->lessThan($this->end)) {
            $buckets[] = $cursor;
            $cursor = $this->bucket === self::BUCKET_WEEK ? $cursor->addWeek() : $cursor->addDay();
        }

        return $buckets;
    }

    /**
     * The bucket starts as calendar days — the keys a card's series is
     * aligned on, and what `to_char(date_trunc(…), 'YYYY-MM-DD')` answers.
     *
     * @return list<string>
     */
    public function bucketKeys(): array
    {
        return array_map(fn (CarbonImmutable $bucket): string => $bucket->toDateString(), $this->buckets());
    }

    private static function lastThirtyDays(CarbonImmutable $today, string $timezone): self
    {
        return self::span(self::DEFAULT_PRESET, self::DEFAULT_PRESET, $today->subDays(29), $today, $timezone);
    }

    private static function custom(Request $request, CarbonImmutable $today, string $timezone): ?self
    {
        $first = self::day($request->string('from')->toString(), $timezone);
        $last = self::day($request->string('to')->toString(), $timezone);

        if ($first === null || $last === null) {
            return null;
        }

        if ($last->greaterThan($today)) {
            $last = $today;
        }

        if ($first->greaterThan($last)) {
            return null;
        }

        // Capped, not refused: the end stays, the start moves up.
        $earliest = $last->subMonthsNoOverflow(self::MAX_MONTHS);

        if ($first->lessThan($earliest)) {
            $first = $earliest;
        }

        return self::span('custom', "custom:{$first->toDateString()}:{$last->toDateString()}", $first, $last, $timezone);
    }

    private static function day(string $value, string $timezone): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        } catch (InvalidFormatException) {
            return null;
        }

        // `2026-02-30` parses as 2 March; only a day that reads back is one.
        return $day instanceof CarbonImmutable && $day->toDateString() === $value ? $day : null;
    }

    private static function span(string $preset, string $key, CarbonImmutable $first, CarbonImmutable $last, string $timezone): self
    {
        $start = $first->startOfDay();
        // Counted on the calendar (UTC has no DST), not as elapsed time: a
        // span across a DST change has a 23- or 25-hour day in it.
        $days = (int) round(CarbonImmutable::parse($start->toDateString(), 'UTC')
            ->diffInDays(CarbonImmutable::parse($last->toDateString(), 'UTC'))) + 1;

        return new self(
            start: $start,
            end: $last->startOfDay()->addDay(),
            bucket: $days <= self::MAX_DAY_BUCKETS ? self::BUCKET_DAY : self::BUCKET_WEEK,
            timezone: $timezone,
            key: $key,
            preset: $preset,
            from: $start->toDateString(),
            to: $last->toDateString(),
        );
    }
}
