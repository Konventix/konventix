import { onMounted, ref, watch } from 'vue';
import { seats as seatsRoute } from '@/routes/admin/events/seating';
import type { LoadStatus } from './useEventPlanData';

type SeatLocation = Konventix.Resources.Data.SeatLocationData;
type LocatedSeat = Konventix.Resources.Data.LocatedSeatData;

/** What a desk hands over: tickets (the admission desk) or people (the competition desk). */
export type SeatSubjectKind = 'admission' | 'user';

/**
 * Where the tickets or the people a check-in desk has selected sit (F3c,
 * D-RES-04): one request to `admin/events/{event}/seating/seats` whenever the
 * selection changes, answered with an entry per id asked, in the order asked.
 * A plain `fetch` like the dashboard cards: `forbidden` (no `view-resources`)
 * is "not for you", the panel hides itself and shows no error; anything else
 * that goes wrong is `failed`.
 *
 * The first look-up waits for `onMounted` — the server render has no `fetch`
 * to a relative URL, and a page opened on a scanned ticket already has a
 * selection. An answer that arrives after the selection moved on is dropped:
 * the desk's queue is longer than a slow request.
 */
export function useSeatLocation(options: {
    eventId: () => string;
    kind: () => SeatSubjectKind;
    ids: () => string[];
    enabled: () => boolean;
}) {
    const entries = ref<LocatedSeat[]>([]);
    const status = ref<LoadStatus>('idle');
    let latest = 0;

    async function lookup(): Promise<void> {
        const ids = options.ids();
        const turn = ++latest;

        if (!options.enabled() || ids.length === 0) {
            entries.value = [];
            status.value = 'idle';

            return;
        }

        status.value = 'loading';

        const kind = options.kind();
        const url = seatsRoute(options.eventId(), {
            query: kind === 'admission' ? { admissions: ids } : { users: ids },
        }).url;

        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (turn !== latest) {
                return;
            }

            if (response.status === 403) {
                entries.value = [];
                status.value = 'forbidden';

                return;
            }

            if (!response.ok) {
                throw new Error(`seats: ${response.status}`);
            }

            const body = (await response.json()) as SeatLocation;

            if (turn !== latest) {
                return;
            }

            entries.value = kind === 'admission' ? body.admissions : body.users;
            status.value = 'ready';
        } catch {
            if (turn === latest) {
                entries.value = [];
                status.value = 'failed';
            }
        }
    }

    watch(
        () => [options.ids().join(','), options.kind(), options.enabled()],
        () => void lookup(),
    );

    onMounted(() => void lookup());

    return { entries, status, lookup };
}
