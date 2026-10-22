import { trans } from 'laravel-vue-i18n';
import { GLYPH_WIDTH_EM } from './labels';
import type { Bbox } from './transform';

/**
 * What the organiser's plan view writes on an occupied seat (F3d, D-RES-05):
 * nothing, the occupant's name, their team, or where they stand in the
 * event's competitions. The data is the occupancy's — `holderName` and
 * `competitionEntries`, both decided by the server for a `view-resources`
 * viewer — and this file turns it into words and a label that fits the seat.
 * Words are looked up when asked for, never at import time (ADR-0068).
 *
 * A person can play in several competitions of one event; the server sends
 * their entries most current first (`SeatCompetitionStatus::rank()`), so the
 * seat shows the first one and the details and the list name them all.
 */
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;
type Entry = Konventix.Resources.Data.SeatCompetitionEntryData;
type Status = Konventix.Resources.Enums.SeatCompetitionStatus;

export type SeatOverlay = 'none' | 'name' | 'team' | 'status';

/** In the order the chooser offers them. */
export const SEAT_OVERLAYS: readonly SeatOverlay[] = [
    'none',
    'name',
    'team',
    'status',
];

export function isSeatOverlay(value: unknown): value is SeatOverlay {
    return (
        typeof value === 'string' &&
        (SEAT_OVERLAYS as readonly string[]).includes(value)
    );
}

/** The chooser's words for each overlay. */
export function seatOverlayLabel(overlay: SeatOverlay): string {
    switch (overlay) {
        case 'name':
            return trans('Name');
        case 'team':
            return trans('Team');
        case 'status':
            return trans('Tournament status');
        default:
            return trans('Nothing');
    }
}

/** A status in words — the same words on the seat, in the list and in the legend. */
export function competitionStatusText(status: Status): string {
    switch (status) {
        case 'incomplete':
            return trans('Team incomplete');
        case 'entered':
            return trans('Entered');
        case 'checked_in':
            return trans('Checked in');
        case 'playing':
            return trans('Playing');
        case 'finished':
            return trans('Finished');
        case 'withdrawn':
            return trans('Withdrawn');
        case 'disqualified':
            return trans('Disqualified');
        case 'cancelled':
            return trans('Called off');
        default:
            return status;
    }
}

/** Every status, in the order the legend lists them. */
export const SEAT_COMPETITION_STATUSES: readonly Status[] = [
    'playing',
    'checked_in',
    'entered',
    'incomplete',
    'finished',
    'disqualified',
    'withdrawn',
    'cancelled',
];

/** An entry that left or will not be played no longer makes the person that team's player on the seat. */
function playsFor(entry: Entry): boolean {
    return !['withdrawn', 'disqualified', 'cancelled'].includes(entry.status);
}

/** The team the seat names: the most current entry the person still plays for. */
export function seatTeam(entries: Entry[]): Entry | null {
    return entries.find(playsFor) ?? null;
}

/** The entry the status overlay shows: the most current one, whatever became of it. */
export function seatStatusEntry(entries: Entry[]): Entry | null {
    return entries[0] ?? null;
}

/**
 * The text the overlay puts on a seat, `null` for none: a free seat, the
 * overlay switched off, or nothing to say (a person in no competition has no
 * team and no status — "not entered" is the absence of a label).
 */
export function seatOverlayText(
    overlay: SeatOverlay,
    place: OccupancyPlace | undefined,
): string | null {
    if (overlay === 'none' || place === undefined || place.bookingId === null) {
        return null;
    }

    const entries = place.competitionEntries ?? [];

    switch (overlay) {
        case 'name':
            if (place.holderName !== null) {
                return place.holderName;
            }

            return place.holderType === 'operator' ? trans('Reserved') : null;
        case 'team':
            return seatTeam(entries)?.teamName ?? null;
        case 'status': {
            const entry = seatStatusEntry(entries);

            return entry === null ? null : competitionStatusText(entry.status);
        }
    }
}

/** The status the seat's marker stands for, when the status overlay is on. */
export function seatOverlayStatus(
    overlay: SeatOverlay,
    place: OccupancyPlace | undefined,
): Status | null {
    if (
        overlay !== 'status' ||
        place === undefined ||
        place.bookingId === null
    ) {
        return null;
    }

    return seatStatusEntry(place.competitionEntries ?? [])?.status ?? null;
}

/** One entry in words, for the details and the list: "Team Rot, CS2 Cup: checked in". */
export function entryDescription(entry: Entry): string {
    const status = competitionStatusText(entry.status);
    const team = entry.teamName ?? trans('Unnamed team');

    return entry.competitionName === null
        ? trans(':team: :status', { team, status })
        : trans(':team, :competition: :status', {
              team,
              competition: entry.competitionName,
              status,
          });
}

/** All of a person's entries in words, `null` when they play in none. */
export function entriesDescription(entries: Entry[]): string | null {
    return entries.length === 0
        ? null
        : entries.map((entry) => entryDescription(entry)).join('; ');
}

/**
 * The marker beside a status: a filled dot while the entry is in play or
 * still to come, a ring once it is over — so the shape, not only the
 * colour, tells the two apart (ADR-0055) — in a semantic token.
 */
export function statusMarker(status: Status): {
    filled: boolean;
    color: string;
} {
    switch (status) {
        case 'playing':
            return { filled: true, color: 'var(--accent)' };
        case 'checked_in':
            return { filled: true, color: 'var(--success)' };
        case 'entered':
            return { filled: true, color: 'var(--text)' };
        case 'incomplete':
            return { filled: true, color: 'var(--warning)' };
        case 'disqualified':
            return { filled: false, color: 'var(--danger)' };
        default:
            return { filled: false, color: 'var(--text-muted)' };
    }
}

/** At least this many characters, or the label is not worth drawing. */
export const MIN_LABEL_CHARS = 2;

/**
 * A seat's label is sized so this many average characters fit across it:
 * "Playing", "Beendet", a first name — a row of seats reads alike, and on a
 * projector showing a whole hall the text stays at a legible size.
 */
export const SEAT_LABEL_CHARS = 7;

/**
 * `text` cut to `maxChars` with an ellipsis; a name that cannot keep three
 * letters and the ellipsis becomes its initials ("Berta Beispiel" → "BB"),
 * which still finds a person on a full hall.
 */
export function fitLabel(text: string, maxChars: number): string {
    const chars = Array.from(text.trim());

    if (chars.length <= maxChars) {
        return chars.join('');
    }

    if (maxChars >= 4) {
        return `${chars
            .slice(0, maxChars - 1)
            .join('')
            .trimEnd()}…`;
    }

    const initials = text
        .trim()
        .split(/\s+/)
        .map((word) => Array.from(word)[0] ?? '')
        .join('');

    return Array.from(initials).slice(0, Math.max(maxChars, 1)).join('');
}

/**
 * A handle cut to `maxChars` with an ellipsis, `null` when it cannot keep
 * three letters and the ellipsis. Unlike a name (`fitLabel`), a handle has no
 * initials to fall back on — `@b` says nothing and could be taken for another
 * person — so a seat too small for it carries no label; the tooltip and the
 * list still name the person in full.
 */
export function fitHandle(handle: string, maxChars: number): string | null {
    const chars = Array.from(handle.trim());

    if (chars.length <= maxChars) {
        return chars.join('');
    }

    return maxChars >= 4
        ? `${chars
              .slice(0, maxChars - 1)
              .join('')
              .trimEnd()}…`
        : null;
}

/**
 * How a label sits on a seat (D-RES-02: always horizontal on screen): the
 * font size in plan millimetres and how many characters fit, from the seat's
 * box *as drawn* — a quarter turn swaps its width and height on screen —
 * less `reserveMm` for a marker before the word. The text takes at most 42 %
 * of the seat's height and is never so large that fewer than
 * `SEAT_LABEL_CHARS` average characters fit across it.
 */
export function seatLabelMetrics(
    box: Bbox,
    quarterTurns: number,
    reserveMm = 0,
): { fontMm: number; maxChars: number } {
    const boxWidth = box.maxX - box.minX;
    const boxHeight = box.maxY - box.minY;
    const turned = quarterTurns % 2 !== 0;
    const width = Math.max((turned ? boxHeight : boxWidth) - reserveMm, 0);
    const height = turned ? boxWidth : boxHeight;
    const usable = width * 0.92;
    const fontMm = Math.max(
        Math.min(height * 0.42, usable / (SEAT_LABEL_CHARS * GLYPH_WIDTH_EM)),
        1,
    );

    return {
        fontMm,
        // The epsilon keeps 7.999… from flooring to seven characters short.
        maxChars: Math.floor(usable / (fontMm * GLYPH_WIDTH_EM) + 1e-6),
    };
}
