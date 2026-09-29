import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { boardData } from '@/routes/admin/competitions';

type Board = Konventix.Competition.Data.BoardData;

/**
 * Keeps the board fresh (board design §6, ruling P6, dated 2026-09-29): a
 * 60-second poll of the JSON endpoint, and nothing else. The channel
 * subscription is switched off until the operator-level Reverb application
 * exists (follow-up issue, final review I1) — this never joins
 * `competition-board.{eventId}` any more, so `push` stays `'down'` and
 * `Board.vue`'s "Live" status is unreachable for now. The poll is the
 * guaranteed path ruling 9 already named.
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
    });

    onBeforeUnmount(() => {
        poll(false);
    });

    return { board, refetch, push };
}
