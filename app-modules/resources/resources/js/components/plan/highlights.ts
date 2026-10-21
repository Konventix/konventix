import { absoluteBbox, elementIndex } from './geometry';
import type { Bbox, Orientation, View } from './transform';
import { orientedViewport } from './transform';
import type { PlanFrame } from './viewpoints';
import { visibleExtent } from './viewpoints';

/**
 * The maths of "this is where they sit" (D-RES-04, F3c): the check-in desks
 * and the seat assignment point at places on the organiser's plan. No Vue, no
 * DOM; `PlanViewScene` draws what these return and `EmbeddedPlanView` keeps
 * the view where the places can be seen.
 *
 * A highlight is drawn in plan millimetres inside the world transform, so its
 * size on screen depends on the zoom: a seat of 800 mm is a few pixels on a
 * whole hall, and a ring that is hard to find is worse than none. The ring is
 * therefore never smaller than `HIGHLIGHT_MIN_RADIUS_PX` on screen
 * (`ringRadiusMm`), however far out the view is.
 */

/** Room around a seat's own box, in plan millimetres. */
export const HIGHLIGHT_PAD_MM = 60;

/** The smallest radius of a highlight ring on screen, in pixels. */
export const HIGHLIGHT_MIN_RADIUS_PX = 18;

/** "Zoom to the seat" shows at least this much of the plan around it, in millimetres, so one seat is not the whole screen. */
export const LOCATE_MIN_EXTENT_MM = 8000;

export type HighlightBox = { id: string; box: Bbox };

/** The boxes of the highlighted places, in the order asked; an id the plan does not draw is left out. */
export function highlightBoxes(
    document: Konventix.Resources.Data.PlanDocumentData,
    ids: readonly string[],
): HighlightBox[] {
    if (ids.length === 0) {
        return [];
    }

    const known = elementIndex(document);

    return ids
        .filter((id) => known.get(id)?.kind === 'place')
        .map((id) => ({ id, box: absoluteBbox(document, id) }));
}

/** One box around all of them, `null` for none. */
export function unionBbox(boxes: readonly Bbox[]): Bbox | null {
    if (boxes.length === 0) {
        return null;
    }

    return boxes.reduce((all, box) => ({
        minX: Math.min(all.minX, box.minX),
        minY: Math.min(all.minY, box.minY),
        maxX: Math.max(all.maxX, box.maxX),
        maxY: Math.max(all.maxY, box.maxY),
    }));
}

/** `box` grown, around its middle, to at least `minExtent` wide and tall. */
export function locateBox(box: Bbox, minExtent = LOCATE_MIN_EXTENT_MM): Bbox {
    const cx = (box.minX + box.maxX) / 2;
    const cy = (box.minY + box.maxY) / 2;
    const halfWidth = Math.max((box.maxX - box.minX) / 2, minExtent / 2);
    const halfHeight = Math.max((box.maxY - box.minY) / 2, minExtent / 2);

    return {
        minX: cx - halfWidth,
        minY: cy - halfHeight,
        maxX: cx + halfWidth,
        maxY: cy + halfHeight,
    };
}

/**
 * The radius of the ring around a place, in plan millimetres: it clears the
 * seat's own box, and on screen it is never smaller than `minPx` — `zoom` and
 * `pxPerUnit` are the scene's (screen pixels per plan millimetre are their
 * product). Unmeasured (`pxPerUnit` 0: not laid out yet, server render) the
 * ring is the seat's own.
 */
export function ringRadiusMm(
    box: Bbox,
    zoom: number,
    pxPerUnit: number,
    minPx = HIGHLIGHT_MIN_RADIUS_PX,
): number {
    const own =
        Math.hypot(box.maxX - box.minX, box.maxY - box.minY) / 2 +
        HIGHLIGHT_PAD_MM;
    const pxPerMm = zoom * pxPerUnit;

    return pxPerMm > 0 ? Math.max(own, minPx / pxPerMm) : own;
}

/**
 * The view that keeps the highlighted places on screen: the one the viewer
 * has when every middle of them is inside the part of the plan it shows, the
 * default view (`null`, the whole plan fitted) when one is out of sight. A
 * remembered, zoomed-in view must not hide the seat the desk was asked about.
 * The orientation is the viewer's and stays.
 */
export function viewRevealing(
    view: View | null,
    orientation: Orientation,
    frame: PlanFrame,
    boxes: readonly Bbox[],
): View | null {
    if (view === null) {
        return null;
    }

    const viewport = orientedViewport(frame.page, orientation);
    const visible = visibleExtent(viewport, view.zoom, orientation);
    const inside = boxes.every((box) => {
        const x = (box.minX + box.maxX) / 2;
        const y = (box.minY + box.maxY) / 2;

        return (
            Math.abs(x - view.panX) <= visible.width / 2 &&
            Math.abs(y - view.panY) <= visible.height / 2
        );
    });

    return inside ? view : null;
}
