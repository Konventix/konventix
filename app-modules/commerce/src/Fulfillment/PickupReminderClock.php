<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Konventix\Commerce\Models\EventSchedule;

/**
 * When the pickup reminder of an event is due (F5c, D-COM-32): the day
 * before the event, in the morning, in the event's own zone — 09:00 on the
 * calendar day before the event's first day, read on the clock where the
 * event is, so a guest in Berlin and an event in New York are both reminded
 * at nine in the morning of the event's world.
 *
 * Works on the event's wall clock (ADR-0027): the calendar day is subtracted
 * from the date as the organiser wrote it and 09:00 is read in the zone
 * afterwards, so the hour is 09:00 on both sides of a clock change — a
 * subtracted `24 hours` would land at 08:00 or 10:00 the morning after the
 * clocks moved. Pure; the sweep passes `now`.
 */
final class PickupReminderClock
{
    /** The hour of the morning, on the event's clock. */
    public const int HOUR = 9;

    /**
     * The instant the reminder becomes due, or null while the schedule does
     * not say when the event starts.
     */
    public static function dueAt(EventSchedule $schedule): ?CarbonImmutable
    {
        $start = $schedule->startsAtInstant();

        if ($start === null) {
            return null;
        }

        $zone = (string) $schedule->timezone;
        $dayBefore = CarbonImmutable::createFromFormat('Y-m-d', $start->setTimezone($zone)->format('Y-m-d'), 'UTC')
            ->subDay()
            ->format('Y-m-d');

        return CarbonImmutable::parse($dayBefore.' '.sprintf('%02d:00:00', self::HOUR), $zone);
    }

    /**
     * Whether the reminder is due at `$now`: its morning has come and the
     * event has not started. Never for a cancelled event or one whose start
     * is unknown.
     */
    public static function isDue(EventSchedule $schedule, CarbonInterface $now): bool
    {
        $dueAt = self::dueAt($schedule);
        $start = $schedule->startsAtInstant();

        if ($dueAt === null || $start === null || $schedule->cancelled_at !== null) {
            return false;
        }

        return $now->greaterThanOrEqualTo($dueAt) && $now->lessThan($start);
    }
}
