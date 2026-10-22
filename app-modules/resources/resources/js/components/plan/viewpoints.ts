import { normalizeHeading } from './stations';
import type { Bbox, Orientation, Point, View, Viewport } from './transform';
import {
    ABSOLUTE_MIN_ZOOM,
    FIT_PADDING,
    MAX_ZOOM,
    clampZoom,
    fitToBbox,
    minZoomFor,
    normalizeQuarterTurns,
    orientationOf,
    orientedViewport,
} from './transform';

/**
 * Viewpoints of the organiser's plan view (D-RES-03): the pure maths that
 * turns "I stand at this station" or "this saved view" into the scene's
 * orientation and view. No Vue, no DOM; the host (`usePlanViewState.ts`)
 * hands the results to `SeatPlanScene`'s `v-model:orientation` and
 * `v-model:view`.
 *
 * A **station** is a viewpoint looking along its heading, and the view is
 * turned so that heading points *up* on screen. A heading is degrees
 * clockwise from the plan's top edge (ADR-0086), the view turns clockwise by
 * `quarterTurns × 90°` and a heading on screen is `heading + 90 · turns`, so
 * the wanted turn is the one that brings it to 0.
 *
 * **Rounding** (D-RES-02: 90° steps only): the heading goes to the nearest
 * quarter, `Math.round` on `heading / 90` — a station looking at 40° shows
 * its heading 40° right of up, one at 50° shows it 40° left of up. The only
 * ties are the odd multiples of 45° and they round clockwise, which puts all
 * four of them in the same place: 45° off, to the left of up (a station
 * looking up-right is shown looking up-left). Nothing is stored: the station
 * keeps its exact heading and the arrow on the plan still shows it.
 */
export type ViewState = {
    orientation: Orientation;
    /** `null`: the default view of the plan (fitted whole). */
    view: View | null;
};

/** What the station projection (`StationData`) says; the rest of it is not needed here. */
export type StationLike = {
    xMm: number;
    yMm: number;
    headingDegrees: number;
};

/** What a saved view says (`PlanViewPresetData`). */
export type PresetLike = {
    quarterTurns: number;
    panX: number;
    panY: number;
    zoom: number;
};

/** A plan's page and the extent of what is drawn on it. */
export type PlanFrame = {
    page: Viewport;
    bbox: Bbox | null;
};

/** The clockwise quarter turns that bring `heading` closest to pointing up on screen. */
export function quarterTurnsForHeading(heading: number): number {
    return normalizeQuarterTurns(-Math.round(normalizeHeading(heading) / 90));
}

/** The orientation that points `heading` up on screen (see the module docblock for the rounding). */
export function orientationForHeading(heading: number): Orientation {
    return orientationOf(quarterTurnsForHeading(heading));
}

/**
 * The part of the plan the view shows, in plan axes: the viewport divided by
 * the zoom, with width and height swapped for a quarter turn (the viewport is
 * already the rendered, swapped one, so the plan's x axis runs along the
 * screen's y axis).
 */
export function visibleExtent(
    viewport: Viewport,
    zoom: number,
    orientation: Orientation,
): { width: number; height: number } {
    const width = viewport.width / zoom;
    const height = viewport.height / zoom;

    return orientation.quarterTurns % 2 === 0
        ? { width, height }
        : { width: height, height: width };
}

/**
 * The pan closest to `target` that still keeps the view on the drawing:
 * where the view is wider than the content on an axis it is centred on the
 * content, otherwise the target is clamped so no edge of the content leaves
 * the view. At the whole-plan zoom this is the plan's centre whichever the
 * station — "stand at the stage and look into the hall" shows the whole
 * hall — and zoomed in the station sits in the middle as far as the plan
 * allows.
 */
export function panWithin(
    target: Point,
    bbox: Bbox | null,
    viewport: Viewport,
    zoom: number,
    orientation: Orientation,
): Point {
    if (bbox === null) {
        return target;
    }

    const visible = visibleExtent(viewport, zoom, orientation);
    const axis = (
        value: number,
        min: number,
        max: number,
        span: number,
    ): number =>
        max - min <= span
            ? (min + max) / 2
            : Math.min(Math.max(value, min + span / 2), max - span / 2);

    return {
        x: axis(target.x, bbox.minX, bbox.maxX, visible.width),
        y: axis(target.y, bbox.minY, bbox.maxY, visible.height),
    };
}

/**
 * The view for standing at `station`: the orientation that points its
 * heading up, the zoom as it is (the whole plan when none has been chosen
 * yet — a viewpoint is where you stand, not how close you look) and the pan
 * on the station as far as the plan allows (`panWithin`).
 */
export function viewForStation(
    station: StationLike,
    frame: PlanFrame,
    current: View | null,
): ViewState {
    const orientation = orientationForHeading(station.headingDegrees);
    const viewport = orientedViewport(frame.page, orientation);
    const fitted = defaultView(frame, orientation);
    const minZoom = minZoomFor(frame.bbox, viewport, FIT_PADDING, orientation);
    const zoom = clampZoom(current?.zoom ?? fitted.zoom, minZoom);
    const pan = panWithin(
        { x: station.xMm, y: station.yMm },
        frame.bbox,
        viewport,
        zoom,
        orientation,
    );

    return { orientation, view: { panX: pan.x, panY: pan.y, zoom } };
}

/** A saved view as the scene wants it: its turn, and its pan and zoom kept inside the scene's limits. */
export function viewForPreset(preset: PresetLike): ViewState {
    return {
        orientation: orientationOf(preset.quarterTurns),
        view: sanitizeView({
            panX: preset.panX,
            panY: preset.panY,
            zoom: preset.zoom,
        }),
    };
}

/** The default view of a plan under `orientation`: the whole drawing, fitted. */
export function defaultView(frame: PlanFrame, orientation: Orientation): View {
    const viewport = orientedViewport(frame.page, orientation);
    const box = frame.bbox ?? {
        minX: 0,
        minY: 0,
        maxX: frame.page.width,
        maxY: frame.page.height,
    };

    return fitToBbox(box, viewport, {
        minZoom: minZoomFor(frame.bbox, viewport, FIT_PADDING, orientation),
        orientation,
    });
}

/** A pan and zoom from the outside (a URL, a device's storage, a saved row) held to what the scene can show. */
export function sanitizeView(view: View): View | null {
    const finite = [view.panX, view.panY, view.zoom].every(Number.isFinite);

    if (!finite || Math.abs(view.panX) > 1e7 || Math.abs(view.panY) > 1e7) {
        return null;
    }

    return {
        panX: Math.round(view.panX),
        panY: Math.round(view.panY),
        zoom: clampZoom(view.zoom, ABSOLUTE_MIN_ZOOM, MAX_ZOOM),
    };
}

/** Two views the eye cannot tell apart: a millimetre of pan (what rounding to whole millimetres costs), a thousandth of zoom. */
export function sameView(a: View | null, b: View | null): boolean {
    if (a === null || b === null) {
        return a === b;
    }

    return (
        Math.abs(a.panX - b.panX) < 1 &&
        Math.abs(a.panY - b.panY) < 1 &&
        Math.abs(a.zoom - b.zoom) < 0.001
    );
}
