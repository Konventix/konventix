import type { Ref } from 'vue';
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';

/**
 * What the public seat plan block fetches (D-RES-07), in the order a visitor
 * needs it: the plan and its occupancy — public, cacheable, no cookie — and,
 * for a signed-in viewer, their own seats. All three are plain `fetch`es of
 * JSON from the addresses the server put in the block's props: the plan has
 * up to ~2000 elements and the block sits in every guest page, so none of it
 * travels as a prop, and the page itself stays the same for everyone.
 *
 * Nothing is fetched before the component is mounted, so the server render
 * and the guest page cache hold only the heading and a placeholder. There is
 * no polling: the occupancy is as of the page view, and `refresh()` (the
 * block's button) asks again, revalidating against the server's ETag. The
 * viewer's own seats are best effort — a refusal or a failure leaves the plan
 * without a highlight, never without the plan. `urls` answers null for a block
 * that resolved to nothing (an unknown, unpublished or unlisted plan): it
 * fetches nothing then.
 *
 * A fourth fetch is on demand and for a signed-in viewer only (D-RES-18,
 * D-RES-19, ADR-0093): `requestProfileLinks()` asks which of the handles the
 * seat card or the list view shows this viewer may open a profile of. The
 * occupancy's own links are a guest's; a member may open more, and the server
 * resolves it per viewer. The endpoint takes at most 25 handles a call, so a
 * long list is asked for in chunks of that size, one after the other. The
 * answers are kept until the next occupancy replaces the names (a profile can
 * change audience in the meantime); a failure leaves the guest link standing,
 * ends the chain (a refusal such as 429 is not answered with more requests) and
 * frees the handles it did not get an answer for, to be asked again.
 */
type PublicSeatplan = Konventix.Resources.Data.PublicSeatplanData;
type Occupancy = Konventix.Resources.Data.PublicSeatplanOccupancyData;
type Mine = Konventix.Resources.Data.MySeatplanData;
type ProfileLinks = Konventix.Resources.Data.PublicSeatProfileLinksData;
type SeatNames = Occupancy['names'];
type RowBlocks = Occupancy['rowBlocks'];

/** What the endpoint takes in one call: `PublicSeatProfileLinksRequestData::MAX_HANDLES`. */
export const PROFILE_LINKS_CHUNK = 25;

export type SeatplanStatus = 'loading' | 'ready' | 'unavailable' | 'error';

export type SeatplanUrls = {
    plan: string;
    occupancy: string;
    mine: string;
    /** Absent on a block cached before the seat card: the card then keeps the guest link. */
    profileLinks?: string | null;
};

type Answer<T> = { status: number; data: T | null };

async function getJson<T>(
    url: string,
    signal: AbortSignal,
    revalidate = false,
): Promise<Answer<T>> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        // `no-cache` still lets the browser answer from its copy once the
        // server says 304; it only forbids using it unasked.
        cache: revalidate ? 'no-cache' : 'default',
        signal,
    });

    if (!response.ok) {
        return { status: response.status, data: null };
    }

    return { status: response.status, data: (await response.json()) as T };
}

export function usePublicSeatplan(
    urls: () => SeatplanUrls | null,
    signedIn: () => boolean,
): {
    status: Ref<SeatplanStatus>;
    plan: Ref<PublicSeatplan | null>;
    occupancy: Ref<Occupancy['places']>;
    /** Whether the event lets people who agreed be named, and the people on places who did (ADR-0089). */
    namesEnabled: Ref<boolean>;
    names: Ref<SeatNames>;
    attendeeNames: Ref<boolean>;
    /** Which blocked places are one row ticket's, with its group name where the event allows (ADR-0090). */
    rowBlocks: Ref<RowBlocks>;
    ownPlaceIds: Ref<string[]>;
    /** The whole row of the viewer's own row ticket, to outline it (ADR-0090). */
    ownRowPlaceIds: Ref<string[]>;
    pickerUrl: Ref<string | null>;
    /** The signed-in viewer's own profile addresses by handle, as far as they were asked for (D-RES-18). */
    profileLinks: Ref<Record<string, string | null>>;
    loadedAt: Ref<Date | null>;
    refreshing: Ref<boolean>;
    load: () => Promise<void>;
    refresh: () => Promise<void>;
    requestProfileLinks: (handles: string[]) => Promise<void>;
} {
    const status = ref<SeatplanStatus>('loading');
    const plan = shallowRef<PublicSeatplan | null>(null);
    const occupancy = shallowRef<Occupancy['places']>({});
    const namesEnabled = ref(false);
    const names = shallowRef<SeatNames>({});
    // #817: the handles the viewer's own answer adds, for an attendee of an
    // event that shows them; laid over the occupancy's names.
    const attendeeNames = ref(false);
    let publicNamesEnabled = false;
    let publicNames: SeatNames = {};
    let attendeeSeatNames: SeatNames = {};
    const rowBlocks = shallowRef<RowBlocks>([]);
    const ownPlaceIds = ref<string[]>([]);
    const ownRowPlaceIds = ref<string[]>([]);
    const pickerUrl = ref<string | null>(null);
    const profileLinks = shallowRef<Record<string, string | null>>({});
    const loadedAt = ref<Date | null>(null);
    const refreshing = ref(false);
    let controller: AbortController | null = null;
    const linksController = new AbortController();
    /** Handles already asked for since the names were last replaced; bumped with them. */
    const askedLinks = new Set<string>();
    let linksEpoch = 0;

    function fresh(): AbortSignal {
        controller?.abort();
        controller = new AbortController();

        return controller.signal;
    }

    /** The viewer's own seats; every failure is "none". */
    async function loadMine(signal: AbortSignal, revalidate: boolean) {
        if (!signedIn()) {
            ownPlaceIds.value = [];
            ownRowPlaceIds.value = [];
            pickerUrl.value = null;
            attendeeSeatNames = {};

            return;
        }

        const known = urls();

        if (known === null) {
            return;
        }

        try {
            const answer = await getJson<Mine>(known.mine, signal, revalidate);

            ownPlaceIds.value = answer.data?.placeIds ?? [];
            ownRowPlaceIds.value = answer.data?.rowPlaceIds ?? [];
            pickerUrl.value = answer.data?.pickerUrl ?? null;
            attendeeSeatNames = answer.data?.attendeeNames ?? {};
        } catch {
            if (!signal.aborted) {
                ownPlaceIds.value = [];
                ownRowPlaceIds.value = [];
                pickerUrl.value = null;
                attendeeSeatNames = {};
            }
        }
    }

    /** The occupancy's names with the attendees' handles (#817) laid over them. */
    function showNames(): void {
        const forAttendees = Object.keys(attendeeSeatNames).length > 0;

        attendeeNames.value = forAttendees;
        namesEnabled.value = publicNamesEnabled || forAttendees;
        names.value = { ...publicNames, ...attendeeSeatNames };
    }

    /**
     * An answer older than this feature has neither field: it names nobody.
     * The names are replaced, never merged — a person who withdrew is gone
     * from the next answer and must be gone from the screen with it. The row
     * blocks are replaced the same way, and an answer from before row tickets
     * has none.
     */
    function takeOccupancy(answer: Occupancy): void {
        occupancy.value = answer.places;
        publicNamesEnabled = answer.namesEnabled === true;
        publicNames = publicNamesEnabled ? (answer.names ?? {}) : {};
        showNames();
        rowBlocks.value = answer.rowBlocks ?? [];
        // The viewer's links belong to the names they were asked for.
        linksEpoch += 1;
        askedLinks.clear();
        profileLinks.value = {};
    }

    /**
     * Which of these handles the signed-in viewer may open a profile of. Asks
     * once per handle per occupancy, in chunks the endpoint accepts; a guest, a
     * block without the address and a handle already known ask nothing. Every
     * failure is "keep the guest link": the handles that got no answer are freed
     * to be asked again, and the chunks after a failed one are not tried.
     */
    async function requestProfileLinks(handles: string[]): Promise<void> {
        const known = urls();

        if (!signedIn() || known === null || !known.profileLinks) {
            return;
        }

        const wanted = [...new Set(handles)].filter(
            (handle) => handle !== '' && !askedLinks.has(handle),
        );

        if (wanted.length === 0) {
            return;
        }

        const epoch = linksEpoch;
        wanted.forEach((handle) => askedLinks.add(handle));

        for (let from = 0; from < wanted.length; from += PROFILE_LINKS_CHUNK) {
            const asked = await askProfileLinks(
                known.profileLinks,
                wanted.slice(from, from + PROFILE_LINKS_CHUNK),
            );

            // The names were replaced while we waited: this answer is about the old ones.
            if (epoch !== linksEpoch) {
                return;
            }

            if (asked === null) {
                wanted
                    .slice(from)
                    .forEach((handle) => askedLinks.delete(handle));

                return;
            }

            profileLinks.value = { ...profileLinks.value, ...asked };
        }
    }

    /** One chunk's answer; null on any refusal or failure. */
    async function askProfileLinks(
        url: string,
        chunk: string[],
    ): Promise<ProfileLinks['links'] | null> {
        try {
            const query = chunk
                .map((handle) => `handles[]=${encodeURIComponent(handle)}`)
                .join('&');
            const answer = await getJson<ProfileLinks>(
                `${url}?${query}`,
                linksController.signal,
            );

            return answer.data?.links ?? null;
        } catch {
            return null;
        }
    }

    async function load(): Promise<void> {
        const known = urls();

        if (known === null) {
            return;
        }

        const signal = fresh();
        status.value = 'loading';

        try {
            const [planAnswer, occupancyAnswer] = await Promise.all([
                getJson<PublicSeatplan>(known.plan, signal),
                getJson<Occupancy>(known.occupancy, signal),
                loadMine(signal, false),
            ]);

            if (signal.aborted) {
                return;
            }

            // A plan withdrawn since the page was rendered answers 404: the
            // block says so rather than showing nothing.
            if (planAnswer.status === 404 || occupancyAnswer.status === 404) {
                status.value = 'unavailable';

                return;
            }

            if (planAnswer.data === null || occupancyAnswer.data === null) {
                status.value = 'error';

                return;
            }

            plan.value = planAnswer.data;
            takeOccupancy(occupancyAnswer.data);
            loadedAt.value = new Date();
            status.value = 'ready';
        } catch {
            if (!signal.aborted) {
                status.value = 'error';
            }
        }
    }

    /** Occupancy and own seats again, revalidated; the plan is kept. */
    async function refresh(): Promise<void> {
        const known = urls();

        if (known === null || refreshing.value || status.value !== 'ready') {
            return;
        }

        const signal = fresh();
        refreshing.value = true;

        try {
            const [occupancyAnswer] = await Promise.all([
                getJson<Occupancy>(known.occupancy, signal, true),
                loadMine(signal, true),
            ]);

            if (signal.aborted) {
                return;
            }

            if (occupancyAnswer.status === 404) {
                status.value = 'unavailable';
            } else if (occupancyAnswer.data !== null) {
                takeOccupancy(occupancyAnswer.data);
                loadedAt.value = new Date();
            }
        } catch {
            /* the old answer stays on screen */
        } finally {
            refreshing.value = false;
        }
    }

    onMounted(load);
    onBeforeUnmount(() => {
        controller?.abort();
        linksController.abort();
    });

    return {
        status,
        plan,
        occupancy,
        namesEnabled,
        names,
        attendeeNames,
        rowBlocks,
        ownPlaceIds,
        ownRowPlaceIds,
        pickerUrl,
        profileLinks,
        loadedAt,
        refreshing,
        load,
        refresh,
        requestProfileLinks,
    };
}
