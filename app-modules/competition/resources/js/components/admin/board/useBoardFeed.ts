import { echo } from '@laravel/echo-vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { boardData } from '@/routes/admin/competitions';
import { pushState } from './boardPush';
import type { PushState } from './boardPush';
import { isNewer } from './boardVersion';
import { createLatestWins } from './latestWins';

type Board = Konventix.Competition.Data.BoardData;

/**
 * Keeps the board fresh (board design §6, #374 D-RVB-06): a refetch of the
 * JSON endpoint on every ping newer than what is shown and once on every
 * (re)subscription, over the operator console's own Reverb application —
 * and a 60-second poll that runs all the time, because neither a dropped
 * connection nor a ping lost in a failed queue job tells the page anything.
 * `push` drives `Board.vue`'s "Live" / "Refreshing every minute" line: up
 * only while the socket is connected and the channel is subscribed
 * (`pushState`). No usable key or a refused subscription leaves it down and
 * the poll carrying the page.
 */
const POLL_MS = 60_000;

export function useBoardFeed(
    initial: Board,
    box: () => number,
): {
    board: Ref<Board>;
    refetch: () => Promise<void>;
    push: Ref<PushState>;
} {
    const board = ref(initial) as Ref<Board>;
    const push = ref<PushState>('down');
    let timer: ReturnType<typeof setInterval> | null = null;
    let channel: string | null = null;
    let subscribed = false;
    let connection = 'disconnected';
    let stopWatchingConnection: (() => void) | null = null;
    const requests = createLatestWins();

    async function refetch(): Promise<void> {
        const ticket = requests.begin();
        const url = boardData.url({
            query: { event: board.value.eventId, box: String(box()) },
        });
        // A same-origin console route the server handed us; nothing typed
        // here steers it.
        const response = await fetch(url, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            return;
        }

        const next = (await response.json()) as Board;

        // Overlapping refetches: only the newest request may apply.
        if (requests.isLatest(ticket)) {
            board.value = next;
        }
    }

    function showPush(): void {
        push.value = pushState(subscribed, connection);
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
                        // Pusher resubscribes on reconnect and `subscribed`
                        // fires again; until then the ping is not live.
                        subscribed = false;
                    }

                    showPush();
                },
            );

            channel = `competition-board.${board.value.eventId}`;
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
                .listen(
                    '.competition.board.changed',
                    (payload: { version?: unknown }) => {
                        if (isNewer(payload.version, board.value.version)) {
                            void refetch();
                        }
                    },
                );
        } catch {
            // No usable Reverb key on this page: the poll carries it.
            push.value = 'down';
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

    return { board, refetch, push };
}
