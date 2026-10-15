/**
 * Pure helpers of the placement dialog (#279): which places a row may not
 * offer because another row already holds them, how the combobox narrows and
 * groups its options, and the body the dialog posts.
 */
export type PlaceOption = {
    id: string;
    ref: string;
    label: string;
    zone: string | null;
    category: string;
};

export type PlacementRow = {
    admissionId: string | null;
    placeId: string;
};

/** The places chosen in every row except `index`: they are taken for that row. */
export function chosenElsewhere(
    chosen: readonly string[],
    index: number,
): Set<string> {
    return new Set(
        chosen.filter((placeId, i) => i !== index && placeId !== ''),
    );
}

/** Options matching the typed term (ref, label or zone), in the given order. */
export function filterPlaces(
    places: readonly PlaceOption[],
    term: string,
): PlaceOption[] {
    const needle = term.trim().toLowerCase();

    if (needle === '') {
        return [...places];
    }

    return places.filter((place) =>
        [place.ref, place.label, place.zone ?? '']
            .join(' ')
            .toLowerCase()
            .includes(needle),
    );
}

/** Consecutive-zone groups, zoneless places last; order inside a zone is kept. */
export function groupByZone(
    places: readonly PlaceOption[],
): { zone: string | null; places: PlaceOption[] }[] {
    const groups = new Map<string | null, PlaceOption[]>();

    for (const place of places) {
        groups.set(place.zone, [...(groups.get(place.zone) ?? []), place]);
    }

    return [...groups.entries()]
        .sort(([a], [b]) =>
            a === null ? 1 : b === null ? -1 : a.localeCompare(b),
        )
        .map(([zone, grouped]) => ({ zone, places: grouped }));
}

/** The rows to post: only rows with a chosen place. */
export function assignmentsOf(
    rows: readonly { admissionId: string | null; placeId: string }[],
): PlacementRow[] {
    return rows
        .filter((row) => row.placeId !== '')
        .map((row) => ({ admissionId: row.admissionId, placeId: row.placeId }));
}
