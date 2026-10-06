import { echo } from '@laravel/echo-vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { chatData } from '@/routes/admin/competitions';
import { pushState } from '../../board/boardPush';
import { createLatestWins } from '../../board/latestWins';
import type { DeskPing } from './inboxFilter';

type Inbox = Konventix.Competition.Data.DeskInboxData;

/**
 * Keeps the desk inbox fresh (spec A7.2): `desk.room.changed` on the
 * console's `competition-desk.{competitionId}` channel (operator Reverb
 * app, like the board) refetches the list and reports the ping, so the
 * open room can refetch its lines; a 15-second poll runs all the time,
 * because a lost ping tells the page nothing, and a refocused tab asks
 * once, since a hidden tab's timers are throttled. A busy event sends many
 * pings a second and every desk tab asks the server for every room, so
 * pings, subscriptions and refocus only *schedule* a refetch (a throttle:
 * at once, then at most one per `COALESCE_MS` while they keep coming, and
 * one after the last), and a request that starts aborts the one still in
 * flight: at most one request is ever open. `live` is true only while the
 * socket is connected and the channel subscribed (`pushState`); no usable
 * Reverb key leaves it false and the poll carries the page.
 */
const POLL_MS = 15_000;

/**
 * Pings, a (re)subscription and a refocus ask for a refetch at most once per
 * this long: the first asks at once (leading edge), the rest wait for the
 * window to pass and run once (trailing edge). A throttle, not a debounce:
 * a steady stream of pings (a bridged CS2 chat) must not starve the list.
 */
export const COALESCE_MS = 1_500;

export function useDeskInboxFeed(
    initial: Inbox,
    onPing: (ping: DeskPing) => void,
): {
    inbox: Ref<Inbox>;
    refetch: () => Promise<void>;
    live: Ref<boolean>;
} {
    const inbox = ref(initial) as Ref<Inbox>;
    const live = ref(false);
    const requests = createLatestWins();
    let timer: ReturnType<typeof setInterval> | null = null;
    let channel: string | null = null;
    let subscribed = false;
    let connection = 'disconnected';
    let stopWatchingConnection: (() => void) | null = null;
    let pending: ReturnType<typeof setTimeout> | null = null;
    let lastStart = Number.NEGATIVE_INFINITY;
    let inFlight: AbortController | null = null;

    async function refetch(): Promise<void> {
        const ticket = requests.begin();

        lastStart = Date.now();
        inFlight?.abort();
        const controller = new AbortController();
        inFlight = controller;

        try {
            // A same-origin console route the server handed us; nothing
            // typed here steers it.
            const response = await fetch(
                chatData(inbox.value.competitionId).url,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    signal: controller.signal,
                },
            );

            if (!response.ok) {
                return;
            }

            const next = (await response.json()) as Inbox;

            // Overlapping refetches: only the newest request may apply.
            if (requests.isLatest(ticket)) {
                inbox.value = next;
            }
        } catch {
            // Offline for a moment, or superseded: the next poll asks again.
        } finally {
            if (inFlight === controller) {
                inFlight = null;
            }
        }
    }

    /**
     * Ask for a refetch: now when none started within `COALESCE_MS`, else
     * once when that window ends. Asking again while one is waiting adds
     * nothing.
     */
    function schedule(): void {
        if (pending !== null) {
            return;
        }

        const wait = lastStart + COALESCE_MS - Date.now();

        if (wait <= 0) {
            void refetch();

            return;
        }

        pending = setTimeout(() => {
            pending = null;
            void refetch();
        }, wait);
    }

    function onVisible(): void {
        if (document.visibilityState === 'visible') {
            schedule();
        }
    }

    function showPush(): void {
        live.value = pushState(subscribed, connection) === 'up';
    }

    onMounted(() => {
        timer = setInterval(() => void refetch(), POLL_MS);
        document.addEventListener('visibilitychange', onVisible);
        window.addEventListener('focus', schedule);

        try {
            const socket = echo();

            connection = socket.connectionStatus();
            stopWatchingConnection = socket.connector.onConnectionChange(
                (status) => {
                    connection = status;

                    if (status !== 'connected') {
                        subscribed = false;
                    }

                    showPush();
                },
            );

            channel = `competition-desk.${inbox.value.competitionId}`;
            socket
                .private(channel)
                .subscribed(() => {
                    subscribed = true;
                    showPush();
                    schedule();
                })
                .error(() => {
                    subscribed = false;
                    showPush();
                })
                .listen('.desk.room.changed', (ping: DeskPing) => {
                    onPing(ping);
                    schedule();
                });
        } catch {
            // No usable Reverb key on this page: the poll carries it.
            live.value = false;
        }
    });

    onBeforeUnmount(() => {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }

        document.removeEventListener('visibilitychange', onVisible);
        window.removeEventListener('focus', schedule);

        if (pending !== null) {
            clearTimeout(pending);
            pending = null;
        }

        inFlight?.abort();
        stopWatchingConnection?.();

        if (channel !== null) {
            try {
                echo().leave(channel);
            } catch {
                // Nothing to leave.
            }
        }
    });

    return { inbox, refetch, live };
}
