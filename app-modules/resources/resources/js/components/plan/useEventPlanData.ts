import { ref } from 'vue';
import { planData } from '@/routes/admin/events/seating';

type View = Konventix.Resources.Data.PlanOrganiserViewData;

/** Where the load stands. `forbidden` is `view-resources` missing: the embedding shows nothing, not an error. */
export type LoadStatus = 'idle' | 'loading' | 'ready' | 'forbidden' | 'failed';

/**
 * The organiser's plan view as JSON, for the places it is embedded in (F3c,
 * D-RES-04): the seat assignment's plan and the check-in desks' seat locator.
 * They fetch it from `admin/events/{event}/seating/plan-data` when it is first
 * needed — every plan document of the event is too much to ship with a page
 * that is mostly a table, and a desk page without a selected guest needs none
 * of it. A plain `fetch`, like the dashboard cards': what the caller needs
 * from a failure is its status (403 is "not for you", not a fault).
 *
 * One load per event; a second `load()` while one runs, or after it worked,
 * does nothing.
 */
export function useEventPlanData(eventId: () => string) {
    const view = ref<View | null>(null);
    const status = ref<LoadStatus>('idle');
    let loadedFor: string | null = null;

    async function load(): Promise<void> {
        const id = eventId();

        if (
            status.value === 'loading' ||
            (status.value === 'ready' && loadedFor === id)
        ) {
            return;
        }

        status.value = 'loading';

        try {
            const response = await fetch(planData(id).url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (response.status === 403) {
                status.value = 'forbidden';

                return;
            }

            if (!response.ok) {
                throw new Error(`plan data: ${response.status}`);
            }

            view.value = (await response.json()) as View;
            loadedFor = id;
            status.value = 'ready';
        } catch {
            status.value = 'failed';
        }
    }

    return { view, status, load };
}
