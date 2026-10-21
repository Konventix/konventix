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
 * Every access is wrapped: a browser that blocks site data throws on
 * `localStorage`, and that must never break the page. The caller reads in
 * `onMounted`, never in setup — the server render has no storage, and a
 * restored view read earlier would hydrate other markup.
 */
export function memoryKey(eventId: string): string {
    return `${FUNCTIONAL_STORAGE_PREFIX}plan-view.${eventId}`;
}

/** The remembered view of `eventId`, or `null`: nothing stored, not allowed, unreadable. */
export function readLastView(eventId: string): PlanViewParams | null {
    if (typeof window === 'undefined' || !functionalCookiesAllowed()) {
        return null;
    }

    try {
        const stored = window.localStorage.getItem(memoryKey(eventId));

        return stored === null ? null : parsePlanViewParams(stored);
    } catch {
        return null;
    }
}

/** Remember `params` for `eventId` — or, when functional storage is refused, forget what was kept. */
export function writeLastView(eventId: string, params: PlanViewParams): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        if (functionalCookiesAllowed()) {
            window.localStorage.setItem(
                memoryKey(eventId),
                planViewSearch(params),
            );
        } else {
            window.localStorage.removeItem(memoryKey(eventId));
        }
    } catch {
        // Site data blocked: the view lasts for this page only.
    }
}
