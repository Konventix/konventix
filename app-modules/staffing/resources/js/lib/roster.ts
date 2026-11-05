import {
    calendarDayInZone,
    formatCalendarDate,
    formatDateTime,
    formatEventDateTime,
    formatEventRange,
    toInstant,
} from '@/lib/datetime';
import { addDays } from '@/lib/suggestDay';
import { existingWindow } from './timeline';

type Shift = Konventix.Staffing.Data.RosterShiftData;
type Day = Konventix.Staffing.Data.RosterDayData;
type Coverage = Shift['coverage'];

/** The roster page's query filters, as `RosterController` echoes them. */
export type RosterFilters = {
    team: string | null;
    day: string | null;
    gaps: boolean;
    mine: boolean;
};

export type RosterView = 'list' | 'timeline';

/**
 * One programme day of the roster list (design §4.1): its shifts in start
 * order. `key` is the day's id, or `other` for the shifts no day of the
 * event's calendar covers; `label` is null only for that last group, whose
 * heading the page words itself.
 */
export type DayGroup = {
    key: string;
    label: string | null;
    shifts: Shift[];
};

/**
 * The roster's shifts grouped by programme day, in the calendar's own day
 * order. A day without shifts is left out; the shifts outside the calendar
 * come last, under `other`, so nothing the server sent goes missing.
 */
export function groupByDay(
    shifts: readonly Shift[],
    days: readonly Day[],
): DayGroup[] {
    const byStart = [...shifts].sort(
        (a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt),
    );
    const known = new Set(days.map((day) => day.dayId));

    const groups: DayGroup[] = days
        .map((day) => ({
            key: day.dayId,
            label: dayLabel(day),
            shifts: byStart.filter((shift) => shift.dayId === day.dayId),
        }))
        .filter((group) => group.shifts.length > 0);

    const other = byStart.filter(
        (shift) => shift.dayId === null || !known.has(shift.dayId),
    );

    if (other.length > 0) {
        groups.push({ key: 'other', label: null, shifts: other });
    }

    return groups;
}

/**
 * A day's own label, or its date worded the operator's way (`@/lib/datetime`
 * is the one place a date is formatted, `DateTimeRenderingTest`). The date is
 * a calendar day, so it is never shifted into anyone's zone.
 */
export function dayLabel(day: Day): string {
    return (
        day.label ??
        formatCalendarDate(day.date, {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
        })
    );
}

/**
 * The tint of a shift row: a coloured left edge per coverage, muted for a
 * draft, struck through for a cancelled shift. The coverage word is always
 * printed beside it — colour is never the only signal.
 */
export function coverageTone(coverage: Coverage): string {
    switch (coverage) {
        case 'full':
            return 'border-l-success';
        case 'pending':
            return 'border-l-warning';
        case 'gap':
            return 'border-l-danger';
        case 'draft':
            return 'border-l-border text-text-muted';
        case 'cancelled':
            return 'border-l-border text-text-muted line-through';
    }
}

const clock: Intl.DateTimeFormatOptions = {
    dateStyle: undefined,
    timeStyle: undefined,
    hour: '2-digit',
    minute: '2-digit',
};

/**
 * A shift's start and end on the event's wall clock (ADR-0027): a lead in
 * Lisbon planning a Berlin LAN reads Berlin's 18:00. The shared
 * `formatEventRange()` writes it — time only, since the day heads the group
 * the row sits in — in the reader's language and on the operator's clock
 * (`18:00–22:00 Uhr`, `18:00 – 22:00`). A shift that runs past midnight of
 * the event's clock gets its two clock times and `+1` instead: `Intl` would
 * add both dates to such a range, which the row already says with the `+1`.
 */
export function formatRange(
    startsAt: string,
    endsAt: string,
    timezone: string,
): string {
    if (endsOnLaterDay(startsAt, endsAt, timezone)) {
        return `${formatEventDateTime(startsAt, timezone, clock)} – ${formatEventDateTime(endsAt, timezone, clock)} +1`;
    }

    return formatEventRange(startsAt, endsAt, timezone, clock);
}

/** Whether a shift ends on a later calendar day than it starts, on the event's clock. */
function endsOnLaterDay(
    startsAt: string,
    endsAt: string,
    timezone: string,
): boolean {
    return (
        calendarDayInZone(endsAt, timezone) >
        calendarDayInZone(startsAt, timezone)
    );
}

/**
 * When a shift starts, worded for the header's "your next shift" line: the
 * weekday and the time on the event's wall clock.
 */
export function formatShiftStart(startsAt: string, timezone: string): string {
    return formatDateTime(startsAt, {
        ...clock,
        weekday: 'short',
        timeZone: timezone,
    });
}

/**
 * An instant as `<input type="time">` wants it — `HH:MM` on a 24-hour clock
 * in the event's zone — whatever clock the operator reads. The editor fills
 * its time fields from this.
 */
export function wallClockTime(instant: string, timezone: string): string {
    return formatDateTime(instant, {
        ...clock,
        hourCycle: 'h23',
        numberingSystem: 'latn',
        timeZone: timezone,
    });
}

/**
 * The shift editor's day and two times as the wall-clock pair `ShiftInput`
 * reads (`Y-m-d\TH:i:s` in the event's zone). An end at or before the start
 * is a night shift and ends on the next morning — without that, a 22:00 to
 * 02:00 door shift could not be entered at all. A time the zone skips on a
 * DST change (02:15 on the spring-forward Sunday) is moved to the clock that
 * exists, so the editor and the server agree on what was saved; a start that
 * moves takes the end along, so the shift keeps its length.
 */
export function composeWindow(
    date: string,
    startTime: string,
    endTime: string,
    timezone?: string,
): { startsAt: string; endsAt: string } {
    const startWall = `${date}T${startTime}:00`;
    const endWall = `${endTime <= startTime ? addDays(date, 1) : date}T${endTime}:00`;

    return timezone === undefined
        ? { startsAt: startWall, endsAt: endWall }
        : existingWindow(startWall, endWall, timezone);
}

/**
 * When a night shift ends, worded for the editor (#660): the result itself
 * — "Saturday, November 21, 02:00" — rather than a rule about what an early
 * end means. Null while the shift ends on its own day (or a time is still
 * missing), because then there is nothing to explain. The end is the one
 * `composeWindow` will send, so a clock the zone skips shows the clock that
 * exists, and it is written on the event's clock, in the reader's language.
 */
export function formatNightEnd(
    date: string,
    startTime: string,
    endTime: string,
    timezone: string,
): string | null {
    if (date === '' || startTime === '' || endTime === '') {
        return null;
    }

    const { endsAt } = composeWindow(date, startTime, endTime, timezone);

    if (endsAt.slice(0, 10) <= date) {
        return null;
    }

    const instant = toInstant(endsAt.slice(0, 16), timezone);

    if (instant === null) {
        return null;
    }

    return formatEventDateTime(instant, timezone, {
        ...clock,
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
}

/**
 * The day a new shift starts on (#668, D-STF): the day the roster is showing
 * (its day filter), else the first day the team has no shift on, else the
 * last day — a team that is covered everywhere gets the end of the event,
 * where the next shift usually goes. A cancelled shift does not cover its
 * day. Returns a `dayId` of `days`, or `''` for an event without days; a
 * filter naming a day the event does not have is ignored, as the toolbar
 * does. Pure: the caller only applies it to a day nobody has picked yet.
 */
export function suggestShiftDay(input: {
    days: readonly Day[];
    shifts: readonly Shift[];
    teamId: string;
    shownDayId: string | null;
}): string {
    const days = [...input.days].sort((a, b) => a.date.localeCompare(b.date));

    if (days.length === 0) {
        return '';
    }

    if (
        input.shownDayId !== null &&
        days.some((day) => day.dayId === input.shownDayId)
    ) {
        return input.shownDayId;
    }

    if (input.teamId !== '') {
        const covered = new Set(
            input.shifts
                .filter(
                    (shift) =>
                        shift.teamId === input.teamId &&
                        shift.state !== 'cancelled',
                )
                .map((shift) => shift.dayId),
        );
        const open = days.find((day) => !covered.has(day.dayId));

        if (open !== undefined) {
            return open.dayId;
        }
    }

    return days[days.length - 1].dayId;
}

/** One role as `ShiftInput` reads it. */
export type RoleBody = {
    id: string | null;
    name: string;
    admissionRole: string;
    requiredHeadcount: number;
};

/**
 * The body of a shift write, shared by the editor and the timeline drop so
 * the two cannot drift: the fields `ShiftInput` reads and nothing else (a
 * role row may carry client-only keys). `version` is sent for an edit only.
 */
export function shiftBody(input: {
    teamId: string;
    title: string;
    startsAt: string;
    endsAt: string;
    roles: readonly RoleBody[];
    version?: number;
}): {
    teamId: string;
    title: string;
    startsAt: string;
    endsAt: string;
    roles: RoleBody[];
    version?: number;
} {
    return {
        teamId: input.teamId,
        title: input.title,
        startsAt: input.startsAt,
        endsAt: input.endsAt,
        roles: input.roles.map((role) => ({
            id: role.id,
            name: role.name,
            admissionRole: role.admissionRole,
            requiredHeadcount: role.requiredHeadcount,
        })),
        ...(input.version === undefined ? {} : { version: input.version }),
    };
}

/** A role row in the editor: the body plus a client-only key, so a row keeps its identity while others come and go. */
export type EditableRole = RoleBody & { key: string };

let roleKeys = 0;

/** A fresh, unsaved role row. */
export function newRole(
    over: Partial<Omit<EditableRole, 'key'>> = {},
): EditableRole {
    roleKeys += 1;

    return {
        id: null,
        name: '',
        admissionRole: 'crew',
        requiredHeadcount: 1,
        ...over,
        key: `role-${roleKeys}`,
    };
}
