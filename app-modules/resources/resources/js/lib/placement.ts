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

/**
 * The tickets whose seat the orga cleared: ticket rows left without a place
 * that hold one in `current`. Extra-seat rows never count (dropping one is
 * what a submission without it already does), nor do rows that had no place.
 */
export function releasesOf(
    rows: readonly {
        kind: 'ticket' | 'extra' | 'seat';
        admissionId: string | null;
        placeId: string;
    }[],
    current: readonly CurrentPlace[],
): string[] {
    return rows
        .filter(
            (row) =>
                row.kind === 'ticket' &&
                row.admissionId !== null &&
                row.placeId === '' &&
                current.some((c) => c.admissionId === row.admissionId),
        )
        .map((row) => row.admissionId as string);
}

/**
 * Whether saving the rows would change anything: false when every placed row
 * already holds its place (a ticket row on its own ticket's seat) and nothing
 * else is booked. A cleared ticket row leaves fewer placed rows than current
 * seats, so a release counts as a change too.
 */
export function hasChanges(
    rows: readonly { admissionId: string | null; placeId: string }[],
    current: readonly CurrentPlace[],
): boolean {
    const placed = rows.filter((row) => row.placeId !== '');

    if (placed.length !== current.length) {
        return true;
    }

    return placed.some(
        (row) =>
            !current.some(
                (c) =>
                    c.placeId === row.placeId &&
                    (row.admissionId === null ||
                        c.admissionId === row.admissionId),
            ),
    );
}

/**
 * Whether a row's place may be emptied: not for a ticket row that holds a
 * seat unless the viewer may release (blanking it would do nothing).
 */
export function mayBlank(
    row: { kind: 'ticket' | 'extra' | 'seat'; admissionId: string | null },
    current: readonly CurrentPlace[],
    canRelease: boolean,
): boolean {
    return (
        canRelease ||
        row.kind !== 'ticket' ||
        !current.some((c) => c.admissionId === row.admissionId)
    );
}

export type CurrentPlace = {
    placeId: string;
    admissionId: string | null;
};

export type DialogRow = {
    key: string;
    kind: 'ticket' | 'extra' | 'seat';
    /** 1-based position among rows of the same kind (extra seats, plain seats). */
    number: number;
    admissionId: string | null;
    holderName: string | null;
    placeId: string;
};

/**
 * The dialog's rows and what they start with. A claim with tickets gets one
 * row per ticket plus (quantity - tickets) unbound extra rows ("+1" seats);
 * one without gets `quantity` plain rows. A ticket row starts with the
 * booking bound to its admission, else with the next unbound current place
 * (seats booked before the binding existed); the unbound places left over
 * start the extra rows. Nothing booked is left out of the form.
 *
 * A row ticket (`rowMode`, ADR-0090 design §7.4) gets one row per ticket and
 * nothing else: its unbound places are the row's, not extra seats, and a
 * ticket without a pick starts empty — the organiser chooses its place in
 * the row, the dialog never seats it by itself.
 */
export function buildRows(
    claim: {
        quantity: number;
        admissions: { id: string; holderName: string | null }[];
    },
    current: readonly CurrentPlace[],
    rowMode = false,
): DialogRow[] {
    if (rowMode) {
        return claim.admissions.map((admission) => ({
            key: admission.id,
            kind: 'ticket' as const,
            number: 0,
            admissionId: admission.id,
            holderName: admission.holderName,
            placeId:
                current.find((c) => c.admissionId === admission.id)?.placeId ??
                '',
        }));
    }

    const ticketIds = new Set(claim.admissions.map((a) => a.id));
    const pool = current
        .filter((c) => c.admissionId === null || !ticketIds.has(c.admissionId))
        .map((c) => c.placeId);

    if (claim.admissions.length === 0) {
        return Array.from({ length: claim.quantity }, (_, i) => ({
            key: `seat-${i}`,
            kind: 'seat' as const,
            number: i + 1,
            admissionId: null,
            holderName: null,
            placeId: pool[i] ?? '',
        }));
    }

    const rows: DialogRow[] = claim.admissions.map((admission) => ({
        key: admission.id,
        kind: 'ticket' as const,
        number: 0,
        admissionId: admission.id,
        holderName: admission.holderName,
        placeId:
            current.find((c) => c.admissionId === admission.id)?.placeId ??
            pool.shift() ??
            '',
    }));

    const extras = Math.max(0, claim.quantity - claim.admissions.length);

    for (let i = 0; i < extras; i++) {
        rows.push({
            key: `extra-${i}`,
            kind: 'extra',
            number: i + 1,
            admissionId: null,
            holderName: null,
            placeId: pool.shift() ?? '',
        });
    }

    return rows;
}

/** What `prefillPlace` did with the place a tap on the plan chose. */
export type PrefillOutcome =
    'filled' | 'already-there' | 'not-offered' | 'no-empty-row';

/**
 * The tap on the plan (F3c, D-RES-04) chose `placeId` for a claim: which row
 * of the dialog takes it. The first row without a place, as long as the claim
 * may have the place at all — it is one of the `offered` places (eligible and
 * free for this claim, plus its own). A place the claim already holds needs
 * nothing; a place that is not offered (another category, or taken since the
 * plan was drawn) and a claim with a place on every row are said to the
 * orga, not silently ignored. Pure: the dialog sets the row it is told.
 */
export function prefillPlace(
    rows: readonly { placeId: string }[],
    placeId: string,
    offered: readonly { id: string }[],
): { outcome: PrefillOutcome; index: number | null } {
    if (rows.some((row) => row.placeId === placeId)) {
        return { outcome: 'already-there', index: null };
    }

    if (!offered.some((place) => place.id === placeId)) {
        return { outcome: 'not-offered', index: null };
    }

    const index = rows.findIndex((row) => row.placeId === '');

    return index === -1
        ? { outcome: 'no-empty-row', index: null }
        : { outcome: 'filled', index };
}
