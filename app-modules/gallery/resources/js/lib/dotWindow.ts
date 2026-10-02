/**
 * The slider's dot bar (D-GAL-08): at most ten dots in a window that
 * slides so the active dot stays inside, centred where it can be and
 * pinned at both ends. First/last arrows (rendered whenever there are more
 * dots than fit) jump to the ends. Pure for Vitest.
 */
export const MAX_DOTS = 10;

export type DotWindow = { start: number; end: number };

export function dotWindow(
    active: number,
    count: number,
    max = MAX_DOTS,
): DotWindow {
    if (count <= 0) {
        return { start: 0, end: -1 };
    }

    if (count <= max) {
        return { start: 0, end: count - 1 };
    }

    const current = Math.min(
        Math.max(Number.isFinite(active) ? Math.trunc(active) : 0, 0),
        count - 1,
    );
    const start = Math.min(
        Math.max(current - Math.floor(max / 2), 0),
        count - max,
    );

    return { start, end: start + max - 1 };
}

/** The slide after or before `current`, wrapping at both ends. */
export function stepSlide(
    current: number,
    count: number,
    delta: -1 | 1,
): number {
    return count <= 0 ? 0 : (current + delta + count) % count;
}
