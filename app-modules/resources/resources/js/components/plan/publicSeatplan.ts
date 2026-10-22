/**
 * The pure half of the public seat plan block (D-RES-07), apart from the
 * fetching (`usePublicSeatplan.ts`) and the markup (`PublicSeatplanBlock.vue`):
 * which elements of the public document the block shows, the state map the
 * read-only scene is handed, and the counts the summary line speaks. No Vue,
 * no DOM, so the rules are pinned by vitest.
 */
import { placeLabel } from './labels';

type PlanView = Konventix.Resources.Data.PlanViewData;
type PlaceState = Konventix.Resources.Enums.PlaceState;
type PublicPlaceState = Konventix.Resources.Enums.PublicPlaceState;
type SeatName = Konventix.Resources.Data.PublicSeatNameData;

export type ShownKinds = {
    stations: boolean;
    annotations: boolean;
};

/**
 * The plan with the stations and annotations the block was told not to show
 * taken out (`showStations`, `showAnnotations`). The server sends both —
 * its answer is the same for every block on the brand, and the switches are
 * per block — so the cut is made here. Anything else stays; the document is
 * already the public subset.
 */
export function shownPlan(plan: PlanView, shown: ShownKinds): PlanView {
    if (shown.stations && shown.annotations) {
        return plan;
    }

    return {
        ...plan,
        document: {
            ...plan.document,
            elements: plan.document.elements.filter(
                (element) =>
                    (shown.stations || element.kind !== 'station') &&
                    (shown.annotations || element.kind !== 'annotation'),
            ),
        },
    };
}

/**
 * What the read-only scene and list are handed: one state per place of the
 * plan. The public wire says free, occupied or blocked; the scene speaks the
 * picker's vocabulary, where an occupied place is `booked` and a blocked one
 * `unavailable`. A place the occupancy answer does not know — the plan was
 * saved after the viewer's copy of it was cached — is not claimed to be
 * free: it reads as unavailable until the next answer. The viewer's own
 * places (from the authenticated fetch) read `mine`, whatever the map says.
 */
export function sceneAvailability(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
    ownPlaceIds: string[] = [],
): Record<string, PlaceState> {
    const own = new Set(ownPlaceIds);
    const states: Record<string, PlaceState> = {};

    for (const element of plan.document.elements) {
        if (element.kind !== 'place') {
            continue;
        }

        if (own.has(element.id)) {
            states[element.id] = 'mine';

            continue;
        }

        switch (occupancy[element.id]) {
            case 'free':
                states[element.id] = 'free';
                break;
            case 'occupied':
                states[element.id] = 'booked';
                break;
            default:
                states[element.id] = 'unavailable';
        }
    }

    return states;
}

export type PlaceCounts = {
    free: number;
    occupied: number;
    blocked: number;
    total: number;
};

/**
 * How many places of the plan are free, occupied or blocked, for the summary
 * line ("12 of 300 places free") — counted from the occupancy answer over the
 * plan's own places, so a stale place id in either does not skew it. An
 * unknown place counts as blocked, as in `sceneAvailability`.
 */
export function placeCounts(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
): PlaceCounts {
    const counts: PlaceCounts = { free: 0, occupied: 0, blocked: 0, total: 0 };

    for (const element of plan.document.elements) {
        if (element.kind !== 'place') {
            continue;
        }

        counts.total += 1;

        switch (occupancy[element.id]) {
            case 'free':
                counts.free += 1;
                break;
            case 'occupied':
                counts.occupied += 1;
                break;
            default:
                counts.blocked += 1;
        }
    }

    return counts;
}

/**
 * The labels of the viewer's own places on this plan, in plan order, for the
 * "Your seat" line.
 */
export function ownPlaceLabels(
    plan: PlanView,
    ownPlaceIds: string[],
): string[] {
    const own = new Set(ownPlaceIds);

    return plan.document.elements
        .filter((element) => element.kind === 'place' && own.has(element.id))
        .map(placeLabel);
}

/**
 * Who is on which place, as the words the scene writes on and says of a seat
 * (ADR-0089): `@handle`, by place id, for the places the plan draws — a name
 * for a place the viewer's copy of the plan does not have (it was saved after
 * the copy was cached) is left out, as is a place the occupancy no longer
 * calls occupied. The server already sends only people who agreed; this adds
 * nothing and keeps nothing it was not sent.
 */
export function seatNameWords(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
    names: Record<string, SeatName>,
): Record<string, string> {
    const words: Record<string, string> = {};

    for (const element of plan.document.elements) {
        const name = names[element.id];

        if (
            element.kind === 'place' &&
            name !== undefined &&
            occupancy[element.id] === 'occupied'
        ) {
            words[element.id] = `@${name.username}`;
        }
    }

    return words;
}

/** The names of the places the plan draws that are still occupied; the list shows these. */
export function shownSeatNames(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
    names: Record<string, SeatName>,
): Record<string, SeatName> {
    const shown: Record<string, SeatName> = {};

    for (const element of plan.document.elements) {
        const name = names[element.id];

        if (
            element.kind === 'place' &&
            name !== undefined &&
            occupancy[element.id] === 'occupied'
        ) {
            shown[element.id] = name;
        }
    }

    return shown;
}
