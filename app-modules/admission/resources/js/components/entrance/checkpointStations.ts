type Row = Konventix.Admission.Data.CheckpointRowData;
type Station = Konventix.Admission.Data.StationData;

/**
 * The Checkpoints tab's station logic (D-ADM-09, #620), kept out of the page so
 * vitest can prove it without mounting anything.
 */

/**
 * A door bound to a station the plan no longer offers: withdrawn, switched off,
 * removed — or one Admission never heard of. The binding stays, and the tab
 * says "no longer on the plan" instead of linking to the plan.
 */
export function stationGone(row: Row): boolean {
    return row.stationId !== null && !(row.station?.onPlan ?? false);
}

/**
 * What the Station select offers while a door is edited: the stations on the
 * plan now, plus the door's own station when it has left the plan (so saving a
 * rename does not silently clear it; the server accepts an unchanged binding).
 * A station Admission has no row for cannot be named and is not offered.
 */
export function stationChoices(
    stations: Station[],
    current: Station | null | undefined,
): Station[] {
    return current != null &&
        !stations.some((station) => station.id === current.id)
        ? [...stations, current]
        : stations;
}
