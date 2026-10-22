import type { SeatOverlay } from './seatOverlays';
import { isSeatOverlay } from './seatOverlays';
import type { QuarterTurns, View } from './transform';
import { normalizeQuarterTurns } from './transform';
import { sanitizeView } from './viewpoints';

/**
 * The organiser's plan view in a URL (D-RES-04: shareable, a beamer link) and
 * in a device's storage (D-RES-03): the same few query parameters in both, so
 * one parser guards what comes from the outside.
 *
 *   plan    the plan (a tab)
 *   turns   clockwise quarter turns, 0..3
 *   x, y    the plan point at the centre, whole millimetres
 *   zoom    the scene's zoom, three decimals
 *   preset  the saved view the numbers came from
 *   station the station they came from
 *   overlay what the seats say (F3d): name, team or status; absent is nothing
 *
 * `turns` alone is an orientation on the default (fitted) view; `x`, `y` and
 * `zoom` come together or not at all. `preset` and `station` are *labels* —
 * the numbers are complete without them — and only mean something while the
 * view still is what the label produces (`usePlanViewState.ts` decides that),
 * so a link survives a preset deleted since. A link with a label and no
 * numbers (`?station=…`) is the label's view. Anything malformed is dropped
 * silently: a link must never break the page.
 */
export type PlanViewParams = {
    planId: string | null;
    presetId: string | null;
    stationId: string | null;
    quarterTurns: QuarterTurns | null;
    view: View | null;
    /** `null` is no overlay — `none` never goes in a URL. */
    overlay: Exclude<SeatOverlay, 'none'> | null;
};

export const EMPTY_PLAN_VIEW_PARAMS: PlanViewParams = {
    planId: null,
    presetId: null,
    stationId: null,
    quarterTurns: null,
    view: null,
    overlay: null,
};

/** The parameters this module owns; any other in a URL is left alone. */
export const PLAN_VIEW_KEYS = [
    'plan',
    'preset',
    'station',
    'turns',
    'x',
    'y',
    'zoom',
    'overlay',
] as const;

/** A ULID, or anything id-shaped: bounded, so a hand-made link cannot fill a storage key. */
function identifier(value: string | null): string | null {
    return value !== null && /^[0-9A-Za-z_-]{1,40}$/.test(value) ? value : null;
}

function integer(value: string | null): number | null {
    return value !== null && /^-?\d{1,9}$/.test(value) ? Number(value) : null;
}

function decimal(value: string | null): number | null {
    return value !== null && /^-?\d{1,9}(\.\d{1,6})?$/.test(value)
        ? Number(value)
        : null;
}

/** `search` is a query string with or without its `?`. */
export function parsePlanViewParams(search: string): PlanViewParams {
    const query = new URLSearchParams(search);
    const turns = integer(query.get('turns'));
    const x = integer(query.get('x'));
    const y = integer(query.get('y'));
    const zoom = decimal(query.get('zoom'));
    const overlay = query.get('overlay');

    return {
        planId: identifier(query.get('plan')),
        presetId: identifier(query.get('preset')),
        stationId: identifier(query.get('station')),
        quarterTurns:
            turns !== null && turns >= 0 && turns <= 3
                ? normalizeQuarterTurns(turns)
                : null,
        view:
            x !== null && y !== null && zoom !== null
                ? sanitizeView({ panX: x, panY: y, zoom })
                : null,
        overlay: isSeatOverlay(overlay) && overlay !== 'none' ? overlay : null,
    };
}

/**
 * Whether the parameters say anything about the view beyond which plan. The
 * overlay counts: a link that asks for the seats' teams is a view, and the
 * device's last one must not replace it.
 */
export function namesAView(params: PlanViewParams): boolean {
    return (
        params.presetId !== null ||
        params.stationId !== null ||
        params.quarterTurns !== null ||
        params.view !== null ||
        params.overlay !== null
    );
}

/** Whether they say anything at all, the plan included. */
export function isEmptyPlanViewParams(params: PlanViewParams): boolean {
    return params.planId === null && !namesAView(params);
}

function writeParams(query: URLSearchParams, params: PlanViewParams): void {
    for (const key of PLAN_VIEW_KEYS) {
        query.delete(key);
    }

    if (params.planId !== null) {
        query.set('plan', params.planId);
    }

    if (params.presetId !== null) {
        query.set('preset', params.presetId);
    }

    if (params.stationId !== null) {
        query.set('station', params.stationId);
    }

    if (params.quarterTurns !== null) {
        query.set('turns', String(params.quarterTurns));
    }

    if (params.view !== null) {
        query.set('x', String(Math.round(params.view.panX)));
        query.set('y', String(Math.round(params.view.panY)));
        query.set('zoom', String(Math.round(params.view.zoom * 1000) / 1000));
    }

    if (params.overlay !== null) {
        query.set('overlay', params.overlay);
    }
}

/** The query string (no `?`) for `params`, in a fixed order. */
export function planViewSearch(params: PlanViewParams): string {
    const query = new URLSearchParams();

    writeParams(query, params);

    return query.toString();
}

/**
 * `currentSearch` with this module's parameters replaced by `params` and
 * everything else kept (a framework's own, a tracking tag): no `?`, empty
 * when nothing is left.
 */
export function mergePlanViewSearch(
    currentSearch: string,
    params: PlanViewParams,
): string {
    const query = new URLSearchParams(currentSearch);

    writeParams(query, params);

    return query.toString();
}
