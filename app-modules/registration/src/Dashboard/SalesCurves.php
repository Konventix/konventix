<?php

declare(strict_types=1);

namespace Konventix\Registration\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;
use Konventix\Registration\Models\Registration;

/**
 * The "Verkaufskurve" card's figures for one brand (#514, step-2 addendum
 * §4): its next event and that event's predecessor (Event answers both,
 * `EventTimeline`, R10), each as confirmed units per day before the event's
 * start day — 0 is the start day, both dates in the dashboard's zone, so a
 * confirmation at 00:30 local on the start day is day 0. A confirmation on
 * or after the start day counts on day 0: the card compares what was sold by
 * the start. One aggregate per event over the `(event_id, status)` index.
 *
 * Answers plain arrays (DashboardCache stores neither models nor objects).
 * The timeline is constructor-injected: this reader is resolved per request
 * by the controller's method injection, never bound as a singleton.
 */
final readonly class SalesCurves
{
    public function __construct(private EventTimeline $timeline) {}

    /**
     * @param  Builder<Registration>  $confirmed  SalesCurveQuery's builder, already authorised
     * @return array{daysToStart: int, next: array{eventId: string, eventName: string, perDay: array<int, int>}|null, previous: array{eventId: string, eventName: string, perDay: array<int, int>}|null}
     */
    public function forBrand(Builder $confirmed, string $brandId, string $timezone, CarbonImmutable $now): array
    {
        $next = $this->timeline->next($brandId, $now);

        if ($next === null) {
            return ['daysToStart' => 0, 'next' => null, 'previous' => null];
        }

        $previous = $this->timeline->previous($brandId, $next->id);

        return [
            'daysToStart' => max(0, self::calendarDaysBetween($now, $next->startsAt, $timezone)),
            'next' => $this->curve($confirmed, $brandId, $next, $timezone),
            'previous' => $previous === null ? null : $this->curve($confirmed, $brandId, $previous, $timezone),
        ];
    }

    /**
     * @param  Builder<Registration>  $confirmed
     * @return array{eventId: string, eventName: string, perDay: array<int, int>}
     */
    private function curve(Builder $confirmed, string $brandId, TimelineEvent $event, string $timezone): array
    {
        $rows = (clone $confirmed)
            ->forBrand($brandId)
            ->where('event_id', $event->id)
            ->toBase()
            ->selectRaw(
                "CAST(? AS date) - CAST((confirmed_at AT TIME ZONE 'UTC') AT TIME ZONE ? AS date) as days_before, sum(quantity) as total",
                [$event->startsAt->setTimezone($timezone)->toDateString(), $timezone],
            )
            ->groupBy('days_before')
            ->get();

        $perDay = [];

        foreach ($rows as $row) {
            $day = max(0, (int) $row->days_before);
            $perDay[$day] = ($perDay[$day] ?? 0) + (int) $row->total;
        }

        return ['eventId' => $event->id, 'eventName' => $event->name, 'perDay' => $perDay];
    }

    /** Calendar days from `$from`'s local day to `$to`'s, counted on the calendar (a DST day has 23 or 25 hours). */
    private static function calendarDaysBetween(CarbonImmutable $from, CarbonImmutable $to, string $timezone): int
    {
        return (int) round(CarbonImmutable::parse($from->setTimezone($timezone)->toDateString(), 'UTC')
            ->diffInDays(CarbonImmutable::parse($to->setTimezone($timezone)->toDateString(), 'UTC'), false));
    }
}
