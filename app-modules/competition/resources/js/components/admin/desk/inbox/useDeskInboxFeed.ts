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
 * because a lost ping tells the page nothing. `live` is true only while the
 * socket is connected and the channel subscribed (`pushState`); no usable
 * Reverb key leaves it false and the poll carries the page.
 */
const POLL_MS = 15_000;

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

    async function refetch(): Promise<void> {
        const ticket = requests.begin();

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
            // Offline for a moment: the next poll asks again.
        }
    }

    function showPush(): void {
        live.value = pushState(subscribed, connection) === 'up';
    }

    onMounted(() => {
        timer = setInterval(() => void refetch(), POLL_MS);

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
                    void refetch();
                })
                .error(() => {
                    subscribed = false;
                    showPush();
                })
                .listen('.desk.room.changed', (ping: DeskPing) => {
                    onPing(ping);
                    void refetch();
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
