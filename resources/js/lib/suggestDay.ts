import { calendarDayInZone } from '@/lib/datetime';

/**
 * Which calendar day a console form should start on (#668).
 *
 * A day here is a `YYYY-MM-DD` string and never a `Date`: a calendar date is
 * not an instant (`.ai/rules/js.md`), so nothing below builds one in the
 * reader's zone, and stepping a day is done on UTC digits where no DST
 * change can eat or repeat an hour. The one place a zone matters is turning
 * an event's *instants* into the days they fall on, and that is the event's
 * zone, not the reader's (`boundsFromInstants`).
 *
 * A suggestion is only ever a prefill: the caller sets it when a form opens
 * or a row is added, and never over something the person typed.
 */

/** The first and last calendar day of an event; null where it has none. */
export type DayBounds = { first: string | null; last: string | null };

/** No bounds: an event without dates, or a form that has no event. */
export const unbounded: DayBounds = { first: null, last: null };

const DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

/** Whether `value` is a real `YYYY-MM-DD` (2026-02-30 is not). */
export function isCalendarDate(value: string | null | undefined): boolean {
    const parts = DATE.exec(value ?? '');

    if (parts === null) {
        return false;
    }

    const [, year, month, day] = parts.map(Number);
    const probe = new Date(Date.UTC(year, month - 1, day));

    return (
        probe.getUTCFullYear() === year &&
        probe.getUTCMonth() === month - 1 &&
        probe.getUTCDate() === day
    );
}

/** The calendar day `days` after a `YYYY-MM-DD`, month and year ends included. */
export function addDays(date: string, days: number): string {
    const [year, month, day] = date.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day + days))
        .toISOString()
        .slice(0, 10);
}

/**
 * The days an event covers from its wall clock (`Y-m-d H:i:s` or
 * `Y-m-dTH:i`, ADR-0027): the digits are already the organizer's, so the
 * date is read off the front and no zone is applied.
 */
export function boundsFromWallClock(
    startsAt: string | null | undefined,
    endsAt: string | null | undefined,
): DayBounds {
    const dayOf = (value: string | null | undefined): string | null => {
        const date = (value ?? '').slice(0, 10);

        return isCalendarDate(date) ? date : null;
    };

    return { first: dayOf(startsAt), last: dayOf(endsAt) };
}

/**
 * The days an event covers from its instants: the day each falls on on the
 * event's own clock, whoever is looking. 23:30 on the 20th in Berlin is
 * still the 20th for a reader in Lisbon, and is 22:30 UTC.
 */
export function boundsFromInstants(
    startsAt: string | null | undefined,
    endsAt: string | null | undefined,
    timezone: string,
): DayBounds {
    const dayOf = (value: string | null | undefined): string | null => {
        if (value === null || value === undefined || value === '') {
            return null;
        }

        if (Number.isNaN(new Date(value).getTime())) {
            return null;
        }

        try {
            return calendarDayInZone(value, timezone);
        } catch {
            // An unknown zone name: no day rather than a wrong one.
            return null;
        }
    };

    return { first: dayOf(startsAt), last: dayOf(endsAt) };
}

/** Whether a day lies inside the bounds; an absent bound does not limit. */
export function withinBounds(date: string, bounds: DayBounds): boolean {
    return (
        (bounds.first === null || date >= bounds.first) &&
        (bounds.last === null || date <= bounds.last)
    );
}

/** How far a search for a free day goes: a year is more than any event. */
const REACH = 400;

/**
 * The day a new row most likely wants, given the days already there:
 *
 * - none yet: the first day of the event;
 * - some: the day after the latest of them (the order they were typed in
 *   does not matter, a sorted list and a shuffled one agree);
 * - an event that starts later than that day is joined at its start;
 * - a day already taken is skipped, so repeated suggestions never repeat;
 * - and nothing outside the event is ever suggested: when the event is
 *   full, the first free day inside it, else an empty string, which is the
 *   form's own "no suggestion".
 *
 * Without any day and without a start there is nothing to derive it from, and
 * the answer is `''` too. Unparseable entries in `existing` (a half-typed
 * date) are ignored.
 */
export function suggestNextDay(
    existing: readonly string[],
    bounds: DayBounds = unbounded,
): string {
    const taken = new Set(existing.filter(isCalendarDate));
    const latest = [...taken].sort().at(-1);

    let candidate = latest === undefined ? bounds.first : addDays(latest, 1);

    if (candidate === null) {
        return '';
    }

    if (bounds.first !== null && candidate < bounds.first) {
        candidate = bounds.first;
    }

    for (let step = 0; step < REACH && taken.has(candidate); step += 1) {
        candidate = addDays(candidate, 1);
    }

    if (withinBounds(candidate, bounds)) {
        return candidate;
    }

    // Past the event's last day: fall back to a gap inside it, if any. Without
    // a first day there is no place to start looking from.
    if (bounds.first === null || bounds.last === null) {
        return '';
    }

    let gap = bounds.first;

    for (let step = 0; step < REACH && gap <= bounds.last; step += 1) {
        if (!taken.has(gap)) {
            return gap;
        }

        gap = addDays(gap, 1);
    }

    return '';
}
