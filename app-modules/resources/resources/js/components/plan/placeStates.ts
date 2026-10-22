import { trans } from 'laravel-vue-i18n';

/**
 * The words for a place's occupancy on the organiser's plan view (D-RES-04),
 * looked up when asked for, never at import time (ADR-0068). The map draws
 * "taken" for booked and held alike and "unavailable" for a blocked place; the
 * details and the list say which, in words — state is never colour alone.
 *
 * A place a row ticket holds (ADR-0090, D-RES-14) is blocked for the group: it
 * reads "Blocked by row ticket", names its row and the buyer's group name, and
 * has an occupant only when somebody picked the seat — an unpicked one says
 * "Seat not picked", never the buyer's name.
 */
type PlaceState = Konventix.Resources.Enums.PlaceState;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

export function occupancyStateText(
    state: PlaceState | undefined,
    entry?: OccupancyPlace,
): string {
    if (entry?.seatRow) {
        return trans('Blocked by row ticket');
    }

    switch (state) {
        case 'booked':
            return trans('Booked');
        case 'held':
            return trans('Held');
        case 'unavailable':
            return trans('Not available');
        case 'mine':
            return trans('Yours');
        default:
            return trans('Free');
    }
}

/**
 * Who has the place, as far as the viewer may know: the name the server
 * sent, "reserved by the organisers" for an orga reservation (it names a
 * person nobody asked to be named), "name not available" for a registration
 * the directory cannot name; `null` for a place nobody has.
 */
export function holderText(entry: OccupancyPlace | undefined): string | null {
    if (entry === undefined || entry.bookingId === null) {
        return null;
    }

    // The seat belongs to the row until somebody picks it.
    if (entry.seatRow && !entry.seatRow.picked) {
        return null;
    }

    if (entry.holderName !== null) {
        return entry.holderName;
    }

    return entry.holderType === 'operator'
        ? trans('Reserved by the organisers')
        : trans('Name not available');
}

/** "Reihe 3 · Row ticket", then the group name — what a row ticket's place belongs to; null for any other place. */
export function seatRowText(entry: OccupancyPlace | undefined): string | null {
    const row = entry?.seatRow;

    if (!row) {
        return null;
    }

    return [row.label, trans('Row ticket'), row.groupName]
        .filter((part): part is string => !!part)
        .join(' · ');
}

/** "Seat not picked" on a row ticket's place nobody has chosen yet; null otherwise. */
export function seatNotPickedText(
    entry: OccupancyPlace | undefined,
): string | null {
    return entry?.seatRow && !entry.seatRow.picked
        ? trans('Seat not picked')
        : null;
}

/**
 * The tooltip and accessible name of a row ticket's place on the console plan:
 * "A-1: Reihe 3 · Row ticket · Clan XY · Anna Beispiel", or "· Seat not picked"
 * where nobody has chosen it. `null` for any other place, which keeps its
 * plain label.
 */
export function seatRowTitle(
    label: string,
    entry: OccupancyPlace | undefined,
): string | null {
    const row = seatRowText(entry);

    if (row === null) {
        return null;
    }

    return trans(':place: :state', {
        place: label,
        state: [row, holderText(entry) ?? seatNotPickedText(entry)]
            .filter((part): part is string => !!part)
            .join(' · '),
    });
}
