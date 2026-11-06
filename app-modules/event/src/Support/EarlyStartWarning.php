<?php

declare(strict_types=1);

namespace Konventix\Event\Support;

use Carbon\CarbonInterface;
use Konventix\Event\Data\EventWarningData;
use Konventix\Event\Models\Event;

/**
 * D-EVL-03: Start warns, and does not block, when the event begins more than a
 * day away. The console's dialog builds this sentence in the browser
 * (`transitionConfirm.ts`, `daysUntilStart()`); the token API has no dialog, so
 * the answer to `:start` carries it. Same arithmetic: "more than a day" is
 * judged on the instants, the day count on the calendar dates in the event's
 * own zone (a start 30 hours ahead is one day away or two, depending on the
 * clock).
 */
final class EarlyStartWarning
{
    public const string CODE = 'starts_more_than_a_day_away';

    public static function for(Event $event, ?CarbonInterface $now = null): ?EventWarningData
    {
        $now ??= now();
        $start = $event->startsAtInstant();

        if ($start->getTimestamp() - $now->getTimestamp() <= 86400) {
            return null;
        }

        $zone = $event->timezone;
        $days = max(1, (int) $now->copy()->setTimezone($zone)->startOfDay()->diffInDays($start->copy()->setTimezone($zone)->startOfDay()));
        $sameYear = $start->copy()->setTimezone($zone)->year === $now->copy()->setTimezone($zone)->year;

        return new EventWarningData(
            self::CODE,
            __(':name starts on :date, :in. Start it now only if the doors really open early.', [
                'name' => $event->name,
                'date' => $start->copy()->setTimezone($zone)->translatedFormat($sameYear ? 'F j' : 'F j, Y'),
                'in' => trans_choice('{1} in :count day|[2,*] in :count days', $days, ['count' => $days]),
            ]),
            $days,
        );
    }
}
