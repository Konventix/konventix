import {
    FUNCTIONAL_STORAGE_PREFIX,
    functionalCookiesAllowed,
} from '@/lib/cookiePreferences';
import type { PlanViewParams } from './planViewParams';
import { parsePlanViewParams, planViewSearch } from './planViewParams';

/**
 * The last plan view of an event, remembered per device (D-RES-03): the
 * organiser who walked the hall with a tablet opens the page again on the
 * view they left, without a link. A convenience of the device, so it lives
 * in `localStorage` — one key per event, the value the same query string the
 * URL carries (`planViewParams.ts`), validated by the same parser on the way
 * back — and only while functional storage is allowed (WP194 §3.6, the
 * `useAppearance` pattern): refused, nothing is read and nothing is written,
 * and what an earlier "yes" left behind is removed at once. Withdrawing the
 * consent clears the key through `clearFunctionalStorage()`, which owns the
 * prefix.
 *
 * The places the plan view is embedded in (F3c: the seat assignment, the two
 * check-in desks) each keep a view of their own beside the page's — the
 * `surface` is part of the key — so a zoomed-in view of the beamer page never
 * hides the seat a desk was asked about, and the desk's turn does not move the
 * organiser's page. Same consent, same parser, same prefix, so withdrawing the
 * consent clears them all.
 *
 * Every access is wrapped: a browser that blocks site data throws on
 * `localStorage`, and that must never break the page. The caller reads in
 * `onMounted`, never in setup — the server render has no storage, and a
 * restored view read earlier would hydrate other markup.
 */
export function memoryKey(
    eventId: string,
    surface: string | null = null,
): string {
    return `${FUNCTIONAL_STORAGE_PREFIX}plan-view.${eventId}${surface === null ? '' : `.${surface}`}`;
}

/** The remembered view of `eventId` (on `surface`, when it is an embedding), or `null`: nothing stored, not allowed, unreadable. */
export function readLastView(
    eventId: string,
    surface: string | null = null,
): PlanViewParams | null {
    if (typeof window === 'undefined' || !functionalCookiesAllowed()) {
        return null;
    }

    try {
        const stored = window.localStorage.getItem(memoryKey(eventId, surface));

        return stored === null ? null : parsePlanViewParams(stored);
    } catch {
        return null;
    }
}

/** Remember `params` for `eventId` — or, when functional storage is refused, forget what was kept. */
export function writeLastView(
    eventId: string,
    params: PlanViewParams,
    surface: string | null = null,
): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        if (functionalCookiesAllowed()) {
            window.localStorage.setItem(
                memoryKey(eventId, surface),
                planViewSearch(params),
            );
        } else {
            window.localStorage.removeItem(memoryKey(eventId, surface));
        }
    } catch {
        // Site data blocked: the view lasts for this page only.
    }
}
