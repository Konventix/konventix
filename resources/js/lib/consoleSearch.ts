import { normalizeSearch } from '@/lib/navSearch';
import {
    index as searchPage,
    results as searchResults,
} from '@/routes/admin/search';

/**
 * The console search (#677, ADR-0099): what the palette, the results page and the
 * sidebar share. The server owns the rules (scope, rights, limits); this file only
 * builds the URLs and prints a hit.
 */

/** D-SRC-03: results follow typing after this pause. */
export const CONSOLE_SEARCH_DEBOUNCE_MS = 300;

/** How many rows a group shows in the palette before "All N". */
export const PALETTE_GROUP_ROWS = 4;

/** The most rows the server hands over for one expanded group. */
export const EXPANDED_GROUP_LIMIT = 50;

/** `event`: the picked event, `brand`: the picked brand, `all`: the person's whole reach. */
export type SearchScope = 'event' | 'brand' | 'all';

export type ConsoleSearchAnswer = Konventix.Platform.Data.ConsoleSearchData;
export type SearchGroup = Konventix.Platform.Data.SearchGroupData;
export type SearchResultRow = Konventix.Platform.Data.SearchResultData;

/**
 * The palette's live search is a POST with the term in the body, not a GET
 * with `?q=`: it fires on every pause while typing, and a typed name or
 * address would land in the ingress access log again and again. The results
 * page keeps `?q=` (D-SRC-02), as list pages do.
 */
export function searchResultsRequest(
    term: string,
    scope: SearchScope,
    types: string[] = [],
    limit?: number,
): { url: string; body: Record<string, unknown> } {
    return {
        url: searchResults().url,
        body: {
            q: term,
            scope,
            ...(types.length > 0 ? { types } : {}),
            ...(limit !== undefined ? { limit } : {}),
        },
    };
}

/** The results page for a term; the same search, as a page with a Back button. */
export function searchPageUrl(term: string, scope: SearchScope): string {
    return searchPage({ query: { q: term, scope } }).url;
}

export type Segment = { text: string; mark: boolean };

/**
 * Splits `text` around the first place `term` occurs, ignoring case and accents
 * (the sidebar filter's rule: `weiss` finds `Weiß`), so the template can mark it
 * without `v-html`.
 */
export function highlightSegments(text: string, term: string): Segment[] {
    const needle = normalizeSearch(term);

    if (needle === '') {
        return [{ text, mark: false }];
    }

    const chars = Array.from(text);
    const owner: number[] = [];
    let flat = '';

    chars.forEach((char, index) => {
        const normalized = normalizeSearch(char);

        for (let step = 0; step < normalized.length; step++) {
            owner.push(index);
        }

        flat += normalized;
    });

    const at = flat.indexOf(needle);

    if (at < 0) {
        return [{ text, mark: false }];
    }

    const from = owner[at];
    const to = owner[at + needle.length - 1] + 1;

    return [
        { text: chars.slice(0, from).join(''), mark: false },
        { text: chars.slice(from, to).join(''), mark: true },
        { text: chars.slice(to).join(''), mark: false },
    ].filter((segment) => segment.text !== '');
}
