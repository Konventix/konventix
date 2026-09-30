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
