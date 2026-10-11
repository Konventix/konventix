import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';

type Shift = Konventix.Staffing.Data.RosterShiftData;
type Team = Konventix.Staffing.Data.RosterTeamData;

/** One team's lane of the timeline: its shifts packed into sub-lanes. */
export type Lane = { teamId: string; teamName: string; rows: Row[] };

/** One sub-lane: blocks that never overlap, in start order. */
export type Row = { blocks: Block[] };

/**
 * One shift as the timeline draws it, in minutes of the displayed day on
 * the event's wall clock (0 = midnight, 1440 = the next midnight), clipped
 * to that day.
 */
export type Block = {
    shiftId: string;
    startMin: number;
    endMin: number;
    coverage: string;
    title: string;
    filled: number;
    required: number;
};

const DAY = 24 * 60;

/**
 * Hours past midnight the day's grid keeps visible, so a night shift
 * (22:00–02:00) can be moved and resized in the timeline without leaving
 * it. The range never grows by dragging; the editor covers anything longer.
 */
export const NIGHT_EXTENSION_HOURS = 6;

const VISIBLE_END = DAY + NIGHT_EXTENSION_HOURS * 60;

/** Whole days from `from` to `to`, both `YYYY-MM-DD`. */
function daysBetween(from: string, to: string): number {
    const utc = (date: string): number => {
        const [year, month, day] = date.split('-').map(Number);

        return Date.UTC(year, month - 1, day);
    };

    return Math.round((utc(to) - utc(from)) / 86_400_000);
}

/**
 * An instant as minutes of `date` on the event's wall clock (ADR-0027),
 * unclipped: a night shift's end the next morning at 02:00 is 1560. The
 * conversion goes through `@/lib/datetime`, the one place a zone is read.
 */
export function minutesOnDay(
    instant: string,
    date: string,
    tz: string,
): number {
    const clock = toLocalDateTimeInput(instant, tz);

    if (clock === '') {
        return 0;
    }

    const [day, time] = clock.split('T');
    const [hour, minute] = time.split(':').map(Number);

    return daysBetween(date, day) * DAY + hour * 60 + minute;
}

/**
 * A shift's window on `date`, clipped to the day plus the night extension;
 * null when it misses the day. A shift that starts after midnight belongs to
 * the next day's grid, not to the extension of this one.
 */
function clippedWindow(
    shift: Shift,
    date: string,
    tz: string,
): { startMin: number; endMin: number } | null {
    const start = minutesOnDay(shift.startsAt, date, tz);
    const end = minutesOnDay(shift.endsAt, date, tz);

    if (end <= 0 || start >= DAY) {
        return null;
    }

    return {
        startMin: Math.max(0, start),
        endMin: Math.min(VISIBLE_END, end),
    };
}

/**
 * The hours the day's grid spans: 08:00 to 06:00 the next morning at least
 * (midnight plus the night extension), widened to the earliest start and the
 * latest end of the shifts on that day.
 */
export function hourBounds(
    shifts: readonly Shift[],
    tz: string,
    date: string,
): { startHour: number; endHour: number } {
    let startHour = 8;
    let endHour = 24 + NIGHT_EXTENSION_HOURS;

    for (const shift of shifts) {
        const window = clippedWindow(shift, date, tz);

        if (window === null) {
            continue;
        }

        startHour = Math.min(startHour, Math.floor(window.startMin / 60));
        endHour = Math.max(endHour, Math.ceil(window.endMin / 60));
    }

    return { startHour, endHour };
}

/**
 * The day's lanes: one per team in the roster's team order (an empty team
 * still gets its lane, so a shift can be dropped into it), each team's
 * shifts packed greedily into the first sub-lane they fit — start order,
 * the first row whose last block ends at or before this one's start.
 */
export function layoutDay(
    shifts: readonly Shift[],
    teams: readonly Team[],
    date: string,
    tz: string,
): Lane[] {
    return teams.map((team) => {
        const blocks: Block[] = [];

        for (const shift of shifts) {
            if (shift.teamId !== team.id) {
                continue;
            }

            const window = clippedWindow(shift, date, tz);

            if (window === null) {
                continue;
            }

            blocks.push({
                shiftId: shift.id,
                ...window,
                coverage: shift.coverage,
                title: shift.title,
                filled: shift.filled,
                required: shift.required,
            });
        }

        blocks.sort((a, b) => a.startMin - b.startMin || a.endMin - b.endMin);

        const rows: Row[] = [];

        for (const block of blocks) {
            const row = rows.find(
                (candidate) =>
                    candidate.blocks.at(-1)!.endMin <= block.startMin,
            );

            if (row) {
                row.blocks.push(block);
            } else {
                rows.push({ blocks: [block] });
            }
        }

        return { teamId: team.id, teamName: team.name, rows };
    });
}

/** Minutes rounded to the nearest step (15 by default). */
export function snapMinutes(min: number, step = 15): number {
    return Math.round(min / step) * step;
}

/**
 * A block moved by `deltaMin`, kept inside `[dayStart, dayEnd]` at its own
 * length: moving never stretches a short shift.
 */
export function clampMove(
    block: Block,
    deltaMin: number,
    dayStart: number,
    dayEnd: number,
): { startMin: number; endMin: number } {
    const length = Math.min(block.endMin - block.startMin, dayEnd - dayStart);
    const startMin = Math.min(
        Math.max(block.startMin + deltaMin, dayStart),
        dayEnd - length,
    );

    return { startMin, endMin: startMin + length };
}

/**
 * A block with one edge dragged by `deltaMin`: the edge stays inside
 * `[dayStart, dayEnd]` and at least `minLen` away from the other edge.
 */
export function clampResize(
    block: Block,
    edge: 'start' | 'end',
    deltaMin: number,
    dayStart: number,
    dayEnd: number,
    minLen = 30,
): { startMin: number; endMin: number } {
    if (edge === 'start') {
        const startMin = Math.min(
            Math.max(block.startMin + deltaMin, dayStart),
            block.endMin - minLen,
        );

        return { startMin, endMin: block.endMin };
    }

    const endMin = Math.max(
        Math.min(block.endMin + deltaMin, dayEnd),
        block.startMin + minLen,
    );

    return { startMin: block.startMin, endMin };
}

const pad = (part: number): string => String(part).padStart(2, '0');

/**
 * Minutes of `date` as the wall clock `ShiftInput` reads
 * (`YYYY-MM-DDTHH:mm:00`); 1440 and beyond roll into the next day, so a
 * night shift's end keeps its date.
 */
export function toWallClock(date: string, minutes: number): string {
    const [year, month, day] = date.split('-').map(Number);
    const at = new Date(Date.UTC(year, month - 1, day) + minutes * 60_000);

    return (
        `${at.getUTCFullYear()}-${pad(at.getUTCMonth() + 1)}-${pad(at.getUTCDate())}` +
        `T${pad(at.getUTCHours())}:${pad(at.getUTCMinutes())}:00`
    );
}

/**
 * A wall clock (`YYYY-MM-DDTHH:mm[:ss]` in `tz`) that exists: the hour a
 * spring-forward change skips (02:15 on that Sunday in Berlin) is moved to
 * the clock reading its instant really has (03:15), the same way the server
 * resolves it. A clock that exists comes back unchanged.
 *
 * The hour that occurs twice when the clocks go back (02:30 on the last
 * Sunday of October) is kept as typed and means its FIRST occurrence (the
 * summer-time one): the wall string is what is sent, and the server reads
 * `Y-m-d\TH:i:s` in the event zone, which PHP resolves to the first
 * occurrence.
 */
export function existingWallClock(wall: string, tz: string): string {
    const instant = toInstant(wall, tz);

    if (instant === null) {
        return wall;
    }

    const real = toLocalDateTimeInput(instant, tz);

    return real === wall.slice(0, 16) ? wall : `${real}:00`;
}

/**
 * Minutes of `date` snapped to a clock that exists in `tz`; the minutes of
 * the displayed day when the wall time is skipped by a DST change.
 */
export function existingMinutes(
    date: string,
    minutes: number,
    tz: string,
): number {
    const wall = toWallClock(date, minutes);
    const real = existingWallClock(wall, tz);

    return real === wall
        ? minutes
        : minutes + (Date.parse(`${real}Z`) - Date.parse(`${wall}Z`)) / 60_000;
}

/**
 * A span in minutes of `date` with both edges on clocks that exist: a start
 * the spring change skips moves forward and drags the end along by the same
 * amount (the shift keeps its length); an end in the gap moves alone.
 */
export function existingSpan(
    date: string,
    startMin: number,
    endMin: number,
    tz: string,
): { startMin: number; endMin: number } {
    const start = existingMinutes(date, startMin, tz);

    return {
        startMin: start,
        endMin: existingMinutes(date, endMin + (start - startMin), tz),
    };
}

/**
 * A shift window (`start`, `end` as wall clocks in `tz`) with both edges on
 * clocks that exist. When the START falls into the hour a spring change
 * skips it moves forward, and the end moves by the same amount, so the shift
 * keeps its length instead of losing the skipped hour; an end that lands in
 * the gap on its own moves forward alone.
 */
export function existingWindow(
    start: string,
    end: string,
    tz: string,
): { startsAt: string; endsAt: string } {
    const startsAt = existingWallClock(start, tz);
    const shift =
        Date.parse(`${startsAt.slice(0, 16)}:00Z`) -
        Date.parse(`${start.slice(0, 16)}:00Z`);

    if (shift === 0) {
        return { startsAt, endsAt: existingWallClock(end, tz) };
    }

    const moved = new Date(Date.parse(`${end.slice(0, 16)}:00Z`) + shift);

    return {
        startsAt,
        endsAt: existingWallClock(`${moved.toISOString().slice(0, 16)}:00`, tz),
    };
}

/**
 * The calendar day a shift starting at `startMin` of `date` belongs to: a
 * start past midnight (the +1 area of the grid) is the next day's.
 */
export function landingDate(date: string, startMin: number): string {
    return toWallClock(date, startMin).slice(0, 10);
}
