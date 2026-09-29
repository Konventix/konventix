import { echo } from '@laravel/echo-vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { boardData } from '@/routes/admin/competitions';
import { isNewer } from './boardVersion';

type Board = Konventix.Competition.Data.BoardData;

/**
 * Keeps the board fresh (board design §6): a refetch of the JSON endpoint on
 * every ping newer than what is shown, once on every (re)subscription, and a
 * 60-second poll whenever the socket is not up — which on the admin host may
 * be always (ruling 9 of the board plan), so the poll is the guaranteed path.
 */
const POLL_MS = 60_000;

export function useBoardFeed(
    initial: Board,
    box: () => number,
): {
    board: Ref<Board>;
    refetch: () => Promise<void>;
    push: Ref<'up' | 'down'>;
} {
    const board = ref(initial) as Ref<Board>;
    const push = ref<'up' | 'down'>('down');
    let timer: ReturnType<typeof setInterval> | null = null;
    let channel: string | null = null;

    async function refetch(): Promise<void> {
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

        if (response.ok) {
            board.value = (await response.json()) as Board;
        }
    }

    function poll(on: boolean): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }

        if (on) {
            timer = setInterval(() => void refetch(), POLL_MS);
        }
    }

    onMounted(() => {
        poll(true);

        try {
            channel = `competition-board.${board.value.eventId}`;
            echo()
                .private(channel)
                .subscribed(() => {
                    push.value = 'up';
                    poll(false);
                    void refetch();
                })
                .error(() => {
                    push.value = 'down';
                    poll(true);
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
            // No usable Reverb key on this host: the poll carries the page.
            push.value = 'down';
        }
    });

    onBeforeUnmount(() => {
        poll(false);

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
