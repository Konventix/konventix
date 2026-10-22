import { describe, expect, it } from 'vitest';
import { hall } from './__fixtures__/orientationPlan';
import {
    HIGHLIGHT_MIN_RADIUS_PX,
    HIGHLIGHT_PAD_MM,
    LOCATE_MIN_EXTENT_MM,
    highlightBoxes,
    locateBox,
    ringRadiusMm,
    unionBbox,
    viewRevealing,
} from './highlights';
import { IDENTITY_ORIENTATION, orientationOf } from './transform';

/**
 * D-RES-04 (F3c): where the places a desk points at are, how big their ring
 * is at any zoom, and whether the view in hand still shows them. The hall of
 * `__fixtures__/orientationPlan.ts` has A-1 at (1700, 1200) and A-2 at
 * (2700, 1200), 800 mm each, on a 12 m x 6 m page.
 */
const frame = {
    page: { width: hall.widthMm, height: hall.heightMm },
    bbox: { minX: 1000, minY: 500, maxX: 10000, maxY: 5500 },
};

describe('highlightBoxes', () => {
    it('gives the absolute box of each place asked for, in the order asked', () => {
        expect(highlightBoxes(hall.document, ['a2', 'a1'])).toEqual([
            {
                id: 'a2',
                box: { minX: 2700, minY: 1200, maxX: 3500, maxY: 2000 },
            },
            {
                id: 'a1',
                box: { minX: 1700, minY: 1200, maxX: 2500, maxY: 2000 },
            },
        ]);
    });

    it('leaves out an id the plan does not draw and anything that is not a place', () => {
        expect(
            highlightBoxes(hall.document, ['elsewhere', 'stage', 'zone']),
        ).toEqual([]);
        expect(highlightBoxes(hall.document, [])).toEqual([]);
    });
});

describe('unionBbox and locateBox', () => {
    it('wraps several boxes in one, and none in nothing', () => {
        expect(
            unionBbox([
                { minX: 0, minY: 10, maxX: 5, maxY: 20 },
                { minX: -3, minY: 12, maxX: 4, maxY: 30 },
            ]),
        ).toEqual({ minX: -3, minY: 10, maxX: 5, maxY: 30 });
        expect(unionBbox([])).toBeNull();
    });

    it('grows a seat to a stretch of the plan around it, and leaves a big box as it is', () => {
        const seat = { minX: 1700, minY: 1200, maxX: 2500, maxY: 2000 };
        const grown = locateBox(seat);

        expect(grown.maxX - grown.minX).toBe(LOCATE_MIN_EXTENT_MM);
        expect(grown.maxY - grown.minY).toBe(LOCATE_MIN_EXTENT_MM);
        expect((grown.minX + grown.maxX) / 2).toBe(2100);
        expect((grown.minY + grown.maxY) / 2).toBe(1600);

        const wide = { minX: 0, minY: 0, maxX: 20000, maxY: 100 };

        expect(locateBox(wide)).toEqual({
            minX: 0,
            minY: -3950,
            maxX: 20000,
            maxY: 4050,
        });
    });
});

describe('ringRadiusMm', () => {
    const seat = { minX: 0, minY: 0, maxX: 800, maxY: 800 };
    const own = Math.hypot(800, 800) / 2 + HIGHLIGHT_PAD_MM;

    it("is the seat's own where the view is close enough to see it", () => {
        // 0.5 px per mm: the minimum is 36 mm, far under the seat.
        expect(ringRadiusMm(seat, 1, 0.5)).toBeCloseTo(own);
    });

    it('is never smaller than the minimum on screen, however far out the view is', () => {
        // 0.01 px per mm (a whole hall on a small panel): 18 px are 1800 mm.
        expect(ringRadiusMm(seat, 1, 0.01)).toBeCloseTo(
            HIGHLIGHT_MIN_RADIUS_PX / 0.01,
        );
        expect(ringRadiusMm(seat, 0.5, 0.01)).toBeCloseTo(
            HIGHLIGHT_MIN_RADIUS_PX / 0.005,
        );
    });

    it("is the seat's own before the scene is measured", () => {
        expect(ringRadiusMm(seat, 1, 0)).toBeCloseTo(own);
    });
});

describe('viewRevealing', () => {
    const a1 = { minX: 1700, minY: 1200, maxX: 2500, maxY: 2000 };
    const far = { minX: 9000, minY: 5000, maxX: 9800, maxY: 5800 };

    it('keeps the default view: it shows everything', () => {
        expect(
            viewRevealing(null, IDENTITY_ORIENTATION, frame, [a1, far]),
        ).toBeNull();
    });

    it('keeps a view that shows every place', () => {
        const view = { panX: 2000, panY: 1500, zoom: 2 };

        expect(viewRevealing(view, IDENTITY_ORIENTATION, frame, [a1])).toBe(
            view,
        );
    });

    it('lets go of a zoomed-in view that hides a place, back to the whole plan', () => {
        const view = { panX: 2000, panY: 1500, zoom: 2 };

        expect(
            viewRevealing(view, IDENTITY_ORIENTATION, frame, [a1, far]),
        ).toBeNull();
    });

    it("reads the shown part of the plan along the plan's axes whichever way it is turned", () => {
        // Turned a quarter, the rendered viewBox is 6000 x 12000: at zoom 2 it
        // covers 3000 x 6000 on screen, which is 6000 of the plan's x by 3000
        // of its y.
        const view = { panX: 2000, panY: 1500, zoom: 2 };
        const turned = orientationOf(1);

        expect(viewRevealing(view, turned, frame, [a1])).toBe(view);
        // 5400 mm to the right of the centre is out of 6000 / 2 = 3000 mm of x.
        expect(
            viewRevealing(view, turned, frame, [
                { minX: 7000, minY: 1200, maxX: 7800, maxY: 2000 },
            ]),
        ).toBeNull();
    });
});
