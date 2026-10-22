<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Konventix\Resources\Enums\RowReminderStage;

/**
 * When a row ticket's reminders are due (D-RES-13, design §8): **09:00 on the
 * event's own clock, seven days and one day before the calendar day the event
 * starts on**, and never once it has started.
 *
 * Works on the event's wall clock (ADR-0027): the calendar day is taken in the
 * event's zone and the days are subtracted from the date as the organiser
 * wrote it, 09:00 is read in the zone afterwards — so the hour is 09:00 on
 * both sides of a clock change, where a subtracted `24 hours` would land at
 * 08:00 or 10:00 the morning after the clocks moved. Pure; the sweep passes
 * `now`.
 */
final class RowReminderClock
{
    /** The hour of the morning, on the event's clock. */
    public const int HOUR = 9;

    /**
     * The instant a stage becomes due: 09:00 in `$zone`, `daysBefore()` days
     * before the day `$start` falls on there.
     */
    public static function dueAt(CarbonInterface $start, string $zone, RowReminderStage $stage): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('Y-m-d', $start->copy()->setTimezone($zone)->format('Y-m-d'), 'UTC')
            ->subDays($stage->daysBefore())
            ->format('Y-m-d');

        return CarbonImmutable::parse($day.' '.sprintf('%02d:00:00', self::HOUR), $zone);
    }

    /**
     * The stage whose morning has come and that still counts at `$now`: the
     * **latest** stage already due — an outage that skipped the first morning
     * does not send both mails on the second one — or null before the first
     * morning and from the moment the event starts.
     */
    public static function activeStage(CarbonInterface $start, string $zone, CarbonInterface $now): ?RowReminderStage
    {
        if ($now->greaterThanOrEqualTo($start)) {
            return null;
        }

        foreach (RowReminderStage::latestFirst() as $stage) {
            if ($now->greaterThanOrEqualTo(self::dueAt($start, $zone, $stage))) {
                return $stage;
            }
        }

        return null;
    }
}
