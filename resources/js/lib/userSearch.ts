/** Fewest characters that start a user search; the server enforces it too. */
export const USER_SEARCH_MIN_CHARACTERS = 2;

/** How long typing must pause before a search goes out. */
export const USER_SEARCH_DEBOUNCE_MS = 250;

/**
 * The term a search should be sent for, or null when the input is too short
 * to search (whitespace at the edges does not count).
 */
export function searchableTerm(raw: string): string | null {
    const term = raw.trim();

    return term.length >= USER_SEARCH_MIN_CHARACTERS ? term : null;
}

/**
 * Whether a search queued for `queued` should still go out: the input may
 * have changed (or dropped below the minimum) while the debounce waited.
 */
export function termStillCurrent(queued: string, currentRaw: string): boolean {
    return searchableTerm(currentRaw) === queued;
}

/**
 * Latest-wins bookkeeping for overlapping searches: `begin()` hands out a
 * ticket, `invalidate()` retires every ticket issued so far (the input was
 * cleared), and only the newest, un-retired ticket may apply its answer.
 */
export function createLatestGuard(): {
    begin: () => number;
    invalidate: () => void;
    isLatest: (ticket: number) => boolean;
} {
    let latest = 0;

    return {
        begin: () => ++latest,
        invalidate: () => {
            latest++;
        },
        isLatest: (ticket) => ticket === latest,
    };
}
