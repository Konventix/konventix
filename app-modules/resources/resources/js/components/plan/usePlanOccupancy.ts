import { useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { usePollWhileVisible } from '@/composables/usePollWhileVisible';
import { AVAILABILITY_POLL_MS } from './useAvailabilityPoll';

type Occupancy = Konventix.Resources.Data.PlanOccupancyData;
type PlaceState = Konventix.Resources.Enums.PlaceState;

const EMPTY: Occupancy = { places: {} };

/**
 * Live occupancy of the organiser's plan view (D-RES-04): the plans' who-holds-
 * what, one read model per plan, polled for the plan on screen every 15 s
 * like the picker's availability — through the visible-tab helper, so a
 * background tab asks nothing and a tab coming back asks at once. A plan's
 * first occupancy (a tab nobody opened yet) is fetched when it is chosen; the
 * server sends only the opening plan's with the page.
 *
 * A failed refresh keeps the last occupancy on screen and says so
 * (`failed`): a stale seat map is worse when it looks current.
 *
 * `poll: false` (F3c, the check-in desks' compact plan) takes the interval
 * away and keeps the rest: the occupancy the page arrived with, the fetch of
 * a plan's first occupancy, and `refresh()` for a host that knows something
 * changed. A desk looks at one seat for a moment; five desks polling a hall
 * every 15 s all day would be load for nothing.
 */
export function usePlanOccupancy(options: {
    planId: Ref<string | null>;
    opening: { planId: string | null; occupancy: Occupancy };
    url: (planId: string) => string;
    /** Refresh every 15 s while the tab is visible (the default). */
    poll?: boolean;
}) {
    const byPlan = ref<Record<string, Occupancy>>(
        options.opening.planId === null
            ? {}
            : { [options.opening.planId]: options.opening.occupancy },
    );
    const failed = ref(false);
    const http = useHttp<Record<string, never>, Occupancy>({});
    let inFlight: string | null = null;

    async function refresh(
        planId: string | null = options.planId.value,
    ): Promise<void> {
        if (planId === null || (http.processing && inFlight === planId)) {
            return;
        }

        if (http.processing) {
            http.cancel();
        }

        inFlight = planId;

        try {
            const result = await http.get(options.url(planId));

            byPlan.value = { ...byPlan.value, [planId]: result };
            failed.value = false;
        } catch {
            if (inFlight === planId) {
                failed.value = true;
            }
        } finally {
            if (inFlight === planId) {
                inFlight = null;
            }
        }
    }

    usePollWhileVisible(
        AVAILABILITY_POLL_MS,
        () => void refresh(),
        computed(() => options.poll !== false && options.planId.value !== null),
    );

    watch(options.planId, (id) => {
        if (id !== null && byPlan.value[id] === undefined) {
            void refresh(id);
        }
    });

    const occupancy = computed<Occupancy>(() =>
        options.planId.value === null
            ? EMPTY
            : (byPlan.value[options.planId.value] ?? EMPTY),
    );
    const states = computed<Record<string, PlaceState>>(() => {
        const out: Record<string, PlaceState> = {};

        for (const [id, entry] of Object.entries(occupancy.value.places)) {
            // A row ticket's place is drawn blocked (ADR-0090, D-RES-14): the
            // row is the group's, held or booked, and the details say whose.
            out[id] = entry.seatRow
                ? 'unavailable'
                : (entry.state as PlaceState);
        }

        return out;
    });

    return { occupancy, states, failed, refresh };
}
