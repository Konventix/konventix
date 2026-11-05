import { boundsFromWallClock, suggestNextDay } from '@/lib/suggestDay';

/** One row of the event editor's day set, as `Edit.vue` posts it. */
export type EventDayRow = {
    date: string;
    label: string | null;
    day_ends_at: string | null;
};

/**
 * The row "Add day" appends (#668): the day after the latest one, or the
 * event's first day when there is none yet, and the same "Day ends at" as the
 * day it follows, because a three-day LAN that runs until 03:00 does so on
 * every night. The label stays empty (it names one particular day).
 *
 * The date is `''` — the control stays empty, as before — when there is
 * nothing to derive it from (no days and no start) or the event is already
 * covered, so a suggestion never lies outside the event. A date the operator
 * has typed is never touched: this only builds the new row.
 */
export function nextEventDay(
    days: readonly EventDayRow[],
    startsAt: string,
    endsAt: string,
): EventDayRow {
    const date = suggestNextDay(
        days.map((day) => day.date),
        boundsFromWallClock(startsAt, endsAt),
    );
    const previous = days
        .filter((day) => /^\d{4}-\d{2}-\d{2}$/.test(day.date))
        .sort((a, b) => a.date.localeCompare(b.date))
        .at(-1);

    return {
        date,
        label: null,
        day_ends_at: date === '' ? null : (previous?.day_ends_at ?? null),
    };
}
