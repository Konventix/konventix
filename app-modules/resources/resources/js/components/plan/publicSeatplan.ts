/**
 * The pure half of the public seat plan block (D-RES-07), apart from the
 * fetching (`usePublicSeatplan.ts`) and the markup (`PublicSeatplanBlock.vue`):
 * which elements of the public document the block shows, the state map the
 * read-only scene is handed, and the counts the summary line speaks. No Vue,
 * no DOM, so the rules are pinned by vitest.
 */
import { trans } from 'laravel-vue-i18n';
import { stateText } from './eligibility';
import { placeLabel } from './labels';

type PlanView = Konventix.Resources.Data.PlanViewData;
type PlaceState = Konventix.Resources.Enums.PlaceState;
type PublicPlaceState = Konventix.Resources.Enums.PublicPlaceState;
type Category = Konventix.Resources.Data.CategoryData;
type SeatName = Konventix.Resources.Data.PublicSeatNameData;
type RowBlock = Konventix.Resources.Data.PublicRowBlockData;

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
    /** Blocked places that are not a row ticket's. */
    blocked: number;
    /** Places a row ticket blocks (ADR-0090): not available either, but said so. */
    rowBlocked: number;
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
    rowBlocks: RowBlock[] = [],
): PlaceCounts {
    const counts: PlaceCounts = {
        free: 0,
        occupied: 0,
        blocked: 0,
        rowBlocked: 0,
        total: 0,
    };
    const rowBlocked = rowBlockedPlaces(rowBlocks);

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
            case 'blocked':
                if (rowBlocked.has(element.id)) {
                    counts.rowBlocked += 1;
                } else {
                    counts.blocked += 1;
                }

                break;
            default:
                counts.blocked += 1;
        }
    }

    return counts;
}

/**
 * The places a row ticket blocks (ADR-0090, D-RES-14), by place id, to the
 * block that names them. A block is the occupancy's `rowBlocks` entry; its
 * `groupName` is there only when the event lets the plan name people. A place
 * the occupancy does not call blocked is not in the result: the two answers
 * are one entry, but a client holding an older copy of either is not asked to
 * believe the newer one.
 */
function rowBlockedPlaces(rowBlocks: RowBlock[]): Map<string, RowBlock> {
    const places = new Map<string, RowBlock>();

    for (const block of rowBlocks) {
        for (const placeId of block.placeIds) {
            places.set(placeId, block);
        }
    }

    return places;
}

/**
 * The tooltip and accessible name of each place a row ticket blocks:
 * "A-1: Blocked by row ticket", then " · Clan XY" where the event lets the plan
 * name people and the buyer gave one, then " · @handle" where that seat is
 * picked by a holder who agreed (ADR-0089). With the event's switch off the
 * answer carries neither, so the sentence is the first part alone — nothing is
 * kept back here that was not already left out by the server. An unpicked seat
 * of a row names nobody: it has no entry in `names`.
 */
export function rowBlockTitles(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
    rowBlocks: RowBlock[],
    names: Record<string, SeatName>,
): Record<string, string> {
    const blocks = rowBlockedPlaces(rowBlocks);
    const titles: Record<string, string> = {};

    for (const element of plan.document.elements) {
        const block = blocks.get(element.id);

        if (
            element.kind !== 'place' ||
            block === undefined ||
            occupancy[element.id] !== 'blocked'
        ) {
            continue;
        }

        titles[element.id] = trans(':place: :state', {
            place: placeLabel(element),
            state: rowBlockWords(block, names[element.id]),
        });
    }

    return titles;
}

/** "Blocked by row ticket · Clan XY · @handle", the parts that exist. */
export function rowBlockWords(
    block: RowBlock | undefined,
    name: SeatName | undefined,
): string {
    return [
        trans('Blocked by row ticket'),
        block?.groupName ?? null,
        name === undefined ? null : `@${name.username}`,
    ]
        .filter((part): part is string => part !== null && part !== '')
        .join(' · ');
}

/**
 * What a place's state is called in the list, by place id, for the places a
 * row ticket blocks: "Blocked by row ticket", with the group name behind it
 * where there is one. The handle has its own line in the list (it may be a
 * link), so it is not here.
 */
export function rowBlockStateTexts(
    plan: PlanView,
    occupancy: Record<string, PublicPlaceState>,
    rowBlocks: RowBlock[],
): Record<string, string> {
    const blocks = rowBlockedPlaces(rowBlocks);
    const texts: Record<string, string> = {};

    for (const element of plan.document.elements) {
        const block = blocks.get(element.id);

        if (
            element.kind === 'place' &&
            block !== undefined &&
            occupancy[element.id] === 'blocked'
        ) {
            texts[element.id] = rowBlockWords(block, undefined);
        }
    }

    return texts;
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

/** A place of one of the people a link asked to highlight, with its words. */
export type HighlightedSeat = {
    placeId: string;
    label: string;
    username: string;
};

/**
 * The places of the people a link names (#815, the match page's "where do the
 * players sit"): of the places the plan already names (`shownSeatNames`,
 * ADR-0089), those whose handle is one of `handles`, compared without case like
 * handles everywhere, in plan order. A person the plan does not name is not
 * found, so a highlight shows nothing the plan does not already show.
 */
export function highlightedSeats(
    plan: PlanView,
    shownNames: Record<string, SeatName>,
    handles: readonly string[],
): HighlightedSeat[] {
    const wanted = new Set(handles.map((handle) => handle.toLowerCase()));

    if (wanted.size === 0) {
        return [];
    }

    const seats: HighlightedSeat[] = [];

    for (const element of plan.document.elements) {
        const name = shownNames[element.id];

        if (
            element.kind === 'place' &&
            name !== undefined &&
            wanted.has(name.username.toLowerCase())
        ) {
            seats.push({
                placeId: element.id,
                label: placeLabel(element),
                username: name.username,
            });
        }
    }

    return seats;
}

/**
 * A place may carry a handle while it is occupied, or while it is blocked by a
 * row ticket (ADR-0090: the picked seats of a row). Whether the person agreed
 * is the server's decision; an unpicked seat has no name to show.
 */
function isNameable(
    state: PublicPlaceState | undefined,
    inRowBlock: boolean,
): boolean {
    return state === 'occupied' || (state === 'blocked' && inRowBlock);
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
    rowBlocks: RowBlock[] = [],
): Record<string, string> {
    const words: Record<string, string> = {};
    const rowPlaces = rowBlockedPlaces(rowBlocks);

    for (const element of plan.document.elements) {
        const name = names[element.id];

        if (
            element.kind === 'place' &&
            name !== undefined &&
            isNameable(occupancy[element.id], rowPlaces.has(element.id))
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
    rowBlocks: RowBlock[] = [],
): Record<string, SeatName> {
    const shown: Record<string, SeatName> = {};
    const rowPlaces = rowBlockedPlaces(rowBlocks);

    for (const element of plan.document.elements) {
        const name = names[element.id];

        if (
            element.kind === 'place' &&
            name !== undefined &&
            isNameable(occupancy[element.id], rowPlaces.has(element.id))
        ) {
            shown[element.id] = name;
        }
    }

    return shown;
}

/**
 * What the seat card says of one place (D-RES-16, ADR-0093), assembled from the
 * very answers the plan is drawn from — the plan, the occupancy, the names, the
 * row blocks and the viewer's own places — and from nothing else, so the card
 * can never know more than the tooltip and the list already do.
 *
 * - `stateText` is the place's state in words: Free, Taken, Unavailable, Yours,
 *   or "Blocked by row ticket" for a place of a booked row.
 * - `handle` is there only when the occupancy names the place, which the server
 *   does only when the event allows names **and** the person agreed (ADR-0089);
 *   otherwise a taken place is just "Taken". `guestProfileUrl` is the link the
 *   shared answer carries (a guest's); a signed-in viewer's own comes from
 *   `seatCardProfileUrl()`.
 * - `rowTicket` is present for a place a row ticket blocks: the row's label
 *   (public for a booked row, D-RES-17) and the buyer's group name (only under
 *   the event's switch, D-RES-14). Either may be null.
 *
 * `null` for a place the plan does not draw (the occupancy and the plan are
 * cached apart, and a newer plan may have dropped it): the card closes.
 */
export type SeatCard = {
    placeId: string;
    label: string;
    category: string | null;
    state: 'free' | 'taken' | 'unavailable' | 'mine';
    stateText: string;
    handle: string | null;
    guestProfileUrl: string | null;
    rowTicket: { rowLabel: string | null; groupName: string | null } | null;
};

export function seatCardOf(
    plan: PlanView,
    categories: Category[],
    occupancy: Record<string, PublicPlaceState>,
    names: Record<string, SeatName>,
    rowBlocks: RowBlock[],
    ownPlaceIds: string[],
    placeId: string,
): SeatCard | null {
    const element = plan.document.elements.find(
        (candidate) => candidate.kind === 'place' && candidate.id === placeId,
    );

    if (element === undefined) {
        return null;
    }

    const own = ownPlaceIds.includes(placeId);
    const block = rowBlockedPlaces(rowBlocks).get(placeId);
    const inRowBlock = block !== undefined && occupancy[placeId] === 'blocked';
    const state = own
        ? 'mine'
        : occupancy[placeId] === 'free'
          ? 'free'
          : occupancy[placeId] === 'occupied'
            ? 'taken'
            : 'unavailable';
    const name = isNameable(occupancy[placeId], block !== undefined)
        ? names[placeId]
        : undefined;
    const category =
        element.resourceTypeId === null
            ? undefined
            : categories.find(
                  (candidate) => candidate.id === element.resourceTypeId,
              );

    return {
        placeId,
        label: placeLabel(element),
        category: category?.name ?? null,
        state,
        stateText:
            inRowBlock && state !== 'mine'
                ? trans('Blocked by row ticket')
                : stateText(state),
        handle: name?.username ?? null,
        guestProfileUrl: name?.profileUrl ?? null,
        rowTicket: inRowBlock
            ? {
                  rowLabel: block.rowLabel ?? null,
                  groupName: block.groupName ?? null,
              }
            : null,
    };
}

/**
 * The profile address one handle is linked to for this viewer (D-RES-18,
 * D-RES-19). A guest has the shared answer's link, which is the guest's. A
 * signed-in viewer has a rule of their own — more profiles open to a member than
 * to a guest (ADR-0052) — that the server resolves for them: its answer replaces
 * the guest link, `null` included. Until that answer has arrived, or if it never
 * does, the guest link stands: whatever a guest may open, a viewer may open too.
 * The card and the list view share this rule.
 */
function viewerProfileUrl(
    handle: string,
    guestProfileUrl: string | null,
    viewerLinks: Record<string, string | null>,
    signedIn: boolean,
): string | null {
    // Own keys only: a handle may be named like an inherited property.
    if (signedIn && Object.hasOwn(viewerLinks, handle)) {
        return viewerLinks[handle];
    }

    return guestProfileUrl;
}

/** The profile address the card links the handle to (D-RES-18). */
export function seatCardProfileUrl(
    card: Pick<SeatCard, 'handle' | 'guestProfileUrl'>,
    viewerLinks: Record<string, string | null>,
    signedIn: boolean,
): string | null {
    if (card.handle === null) {
        return null;
    }

    return viewerProfileUrl(
        card.handle,
        card.guestProfileUrl,
        viewerLinks,
        signedIn,
    );
}

/**
 * The names the list view prints, with each handle's link resolved for this
 * viewer (D-RES-19) by the very rule of the card. Nothing is added: a handle
 * the occupancy does not name stays unnamed, and for a guest — or before any
 * answer has arrived — the names are returned as they are.
 */
export function viewerSeatNames(
    names: Record<string, SeatName>,
    viewerLinks: Record<string, string | null>,
    signedIn: boolean,
): Record<string, SeatName> {
    if (!signedIn || Object.keys(viewerLinks).length === 0) {
        return names;
    }

    return Object.fromEntries(
        Object.entries(names).map(([placeId, name]) => [
            placeId,
            {
                ...name,
                profileUrl: viewerProfileUrl(
                    name.username,
                    name.profileUrl,
                    viewerLinks,
                    signedIn,
                ),
            },
        ]),
    );
}
