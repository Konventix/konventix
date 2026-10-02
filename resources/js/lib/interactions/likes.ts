/** Optimistic like arithmetic for `LikeButton.vue` (D-INT-04). */
export type LikeState = { count: number; reacted: boolean };

export function toggled(state: LikeState): LikeState {
    return state.reacted
        ? { count: Math.max(0, state.count - 1), reacted: false }
        : { count: state.count + 1, reacted: true };
}

/** The server's answer wins; no answer (refused, offline) rolls back. */
export function settled(
    previous: LikeState,
    server: LikeState | null,
): LikeState {
    return server ?? previous;
}
