import { trans } from 'laravel-vue-i18n';

/**
 * The words for a place's occupancy on the organiser's plan view (D-RES-04),
 * looked up when asked for, never at import time (ADR-0068). The map draws
 * "taken" for booked and held alike and "unavailable" for a blocked place; the
 * details and the list say which, in words — state is never colour alone.
 */
type PlaceState = Konventix.Resources.Enums.PlaceState;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

export function occupancyStateText(state: PlaceState | undefined): string {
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

    if (entry.holderName !== null) {
        return entry.holderName;
    }

    return entry.holderType === 'operator'
        ? trans('Reserved by the organisers')
        : trans('Name not available');
}
