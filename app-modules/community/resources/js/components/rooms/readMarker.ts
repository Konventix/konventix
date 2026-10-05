/**
 * Read-marker writes, debounced to one per `intervalMs` (spec A7.1: one per
 * 10 s). The first sighting goes at once; later ones inside the window fold
 * into one trailing send of the newest id. An id at or below the last one
 * sent is never sent — the server is monotonic too, this only saves the
 * request. ULIDs order by time, so string order is reading order. After
 * `dispose()` nothing is sent any more.
 *
 * Fire-and-forget on purpose: `send` is not awaited and a failed write is
 * not retried — the id still counts as sent. A lost marker only leaves the
 * unread dot on until the next newer line is seen, which sends again; a
 * retry queue would buy nothing the next sighting does not.
 */
export type ReadMarker = {
    seen(messageId: string): void;
    flush(): void;
    dispose(): void;
};

export function createReadMarker(
    send: (messageId: string) => void,
    intervalMs = 10_000,
): ReadMarker {
    let lastSent: string | null = null;
    let pending: string | null = null;
    let lastSentAt = Number.NEGATIVE_INFINITY;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let disposed = false;

    function clearTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function fire(): void {
        timer = null;

        if (
            !disposed &&
            pending !== null &&
            (lastSent === null || pending > lastSent)
        ) {
            lastSent = pending;
            lastSentAt = Date.now();
            send(pending);
        }

        pending = null;
    }

    return {
        seen(messageId: string): void {
            if (disposed || (lastSent !== null && messageId <= lastSent)) {
                return;
            }

            if (pending === null || messageId > pending) {
                pending = messageId;
            }

            if (timer !== null) {
                return;
            }

            const wait = lastSentAt + intervalMs - Date.now();

            if (wait <= 0) {
                fire();
            } else {
                timer = setTimeout(fire, wait);
            }
        },
        flush(): void {
            clearTimer();
            fire();
        },
        dispose(): void {
            clearTimer();
            pending = null;
            disposed = true;
        },
    };
}
