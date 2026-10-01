/**
 * Saves of the theme choice, one at a time, newest value last. A native
 * radio group fires `change` on every arrow key, and a disabled input would
 * drop keyboard focus, so the inputs stay enabled and the selector queues:
 * while a save runs only the latest requested value is kept, and it is sent
 * when the save finishes (unless it equals what was just saved). Values are
 * wrapped because `null` is a real value (the site's default).
 */
export type SaveValue = { value: string | null };

export type SaveQueue = {
    inFlight: SaveValue | null;
    pending: SaveValue | null;
};

export type SaveStep = { state: SaveQueue; send: SaveValue | null };

export const idleSaves: SaveQueue = { inFlight: null, pending: null };

export function requestSave(state: SaveQueue, value: string | null): SaveStep {
    if (state.inFlight === null) {
        return {
            state: { inFlight: { value }, pending: null },
            send: { value },
        };
    }

    return { state: { ...state, pending: { value } }, send: null };
}

export function finishSave(state: SaveQueue): SaveStep {
    const next = state.pending;

    if (next === null || next.value === state.inFlight?.value) {
        return { state: idleSaves, send: null };
    }

    return { state: { inFlight: next, pending: null }, send: next };
}

/**
 * What the radios show: the newest value the member asked for (queued, else
 * in flight), and the saved one when nothing is waiting.
 */
export function shownChoice(
    state: SaveQueue,
    saved: string | null,
): string | null {
    if (state.pending !== null) {
        return state.pending.value;
    }

    return state.inFlight !== null ? state.inFlight.value : saved;
}

/**
 * A save the server refused or never received: forget what was waiting and
 * what was in flight, so the radios fall back to the saved value and nothing
 * is sent afterwards.
 */
export function failSave(): SaveQueue {
    return idleSaves;
}
