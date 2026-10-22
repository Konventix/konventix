import { describe, expect, it } from 'vitest';
import { headingVector } from './stations';
import { IDENTITY_ORIENTATION, rotateVector } from './transform';
import type { Orientation } from './transform';
import {
    defaultView,
    orientationForHeading,
    panWithin,
    quarterTurnsForHeading,
    sameView,
    sanitizeView,
    viewForPreset,
    viewForStation,
    visibleExtent,
} from './viewpoints';

/**
 * D-RES-03: a station is a viewpoint looking along its heading, and the view
 * is turned so that heading points up on screen — to the nearest quarter,
 * with the odd multiples of 45° rounding clockwise.
 */
const frame = {
    page: { width: 12000, height: 6000 },
    bbox: { minX: 1000, minY: 500, maxX: 10000, maxY: 5500 },
};

describe('quarterTurnsForHeading', () => {
    it.each([
        // The four exact headings: the view turns the other way round.
        [0, 0],
        [90, 3],
        [180, 2],
        [270, 1],
        [360, 0],
        [-90, 1],
        [450, 3],
        // Off the axes: the nearest quarter.
        [10, 0],
        [44, 0],
        [46, 3],
        [89.99, 3],
        [134, 3],
        [136, 2],
        [224, 2],
        [226, 1],
        [314, 1],
        [316, 0],
        [350, 0],
        [359.999, 0],
    ])('turns heading %f by %i quarter turns', (heading, turns) => {
        expect(quarterTurnsForHeading(heading)).toBe(turns);
    });

    it.each([
        // The ties are the odd multiples of 45° and round clockwise.
        [45, 3],
        [135, 2],
        [225, 1],
        [315, 0],
    ])(
        'rounds the tie at %i° clockwise, to %i quarter turns',
        (heading, turns) => {
            expect(quarterTurnsForHeading(heading)).toBe(turns);
        },
    );

    it('brings every heading within 45° of up on screen', () => {
        for (let heading = 0; heading < 360; heading += 0.5) {
            const onScreen = rotateVector(
                headingVector(heading),
                orientationForHeading(heading),
            );

            // Pointing up means -y dominates x; 45° off is the boundary.
            expect(-onScreen.y).toBeGreaterThanOrEqual(
                Math.abs(onScreen.x) - 1e-9,
            );
        }
    });

    it('points the four exact headings straight up', () => {
        for (const heading of [0, 90, 180, 270]) {
            const onScreen = rotateVector(
                headingVector(heading),
                orientationForHeading(heading),
            );

            expect(onScreen).toEqual({ x: 0, y: -1 });
        }
    });

    it("leaves a station looking up in the plan's own orientation", () => {
        expect(orientationForHeading(0)).toBe(IDENTITY_ORIENTATION);
    });
});

describe('visibleExtent', () => {
    it('is the viewport over the zoom, swapped back to plan axes for a quarter turn', () => {
        const even: Orientation = { quarterTurns: 2 };
        const odd: Orientation = { quarterTurns: 1 };

        expect(visibleExtent({ width: 12000, height: 6000 }, 2, even)).toEqual({
            width: 6000,
            height: 3000,
        });
        // The rendered viewport of a quarter turn is the swapped page.
        expect(visibleExtent({ width: 6000, height: 12000 }, 2, odd)).toEqual({
            width: 6000,
            height: 3000,
        });
    });
});

describe('panWithin', () => {
    const viewport = frame.page;

    it('centres on the content where the view is wider than it', () => {
        expect(
            panWithin(
                { x: 9500, y: 5000 },
                frame.bbox,
                viewport,
                1,
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 5500, y: 3000 });
    });

    it("centres on the target while it fits, and clamps it at the content's edge", () => {
        expect(
            panWithin(
                { x: 5000, y: 3000 },
                frame.bbox,
                viewport,
                4,
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 5000, y: 3000 });
        // 3000 x 1500 visible: the pan keeps half of it inside the content.
        expect(
            panWithin(
                { x: 9500, y: 5000 },
                frame.bbox,
                viewport,
                4,
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 8500, y: 4750 });
        expect(
            panWithin(
                { x: 0, y: 0 },
                frame.bbox,
                viewport,
                4,
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 2500, y: 1250 });
    });

    it('takes the target as it is for a plan with nothing on it', () => {
        expect(
            panWithin(
                { x: 100, y: 200 },
                null,
                viewport,
                1,
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 100, y: 200 });
    });

    it('clamps the same way under a quarter turn, where the page is swapped', () => {
        expect(
            panWithin(
                { x: 9500, y: 5000 },
                frame.bbox,
                { width: 6000, height: 12000 },
                4,
                { quarterTurns: 1 },
            ),
        ).toEqual({ x: 8500, y: 4750 });
    });
});

describe('viewForStation', () => {
    const stage = { xMm: 9500, yMm: 5000, headingDegrees: 180 };

    it('turns the view to look along the heading and shows the whole plan when none was chosen', () => {
        const state = viewForStation(stage, frame, null);

        expect(state.orientation.quarterTurns).toBe(2);
        expect(state.view).toEqual({ panX: 5500, panY: 3000, zoom: 1 });
        expect(state.view).toEqual(defaultView(frame, state.orientation));
    });

    it('keeps the zoom it was at and pans to the station as far as the plan allows', () => {
        const state = viewForStation(stage, frame, {
            panX: 0,
            panY: 0,
            zoom: 4,
        });

        expect(state.orientation.quarterTurns).toBe(2);
        expect(state.view).toEqual({ panX: 8500, panY: 4750, zoom: 4 });
    });

    it('never zooms out past the whole plan', () => {
        const state = viewForStation(stage, frame, {
            panX: 0,
            panY: 0,
            zoom: 0.1,
        });

        expect(state.view?.zoom).toBe(1);
    });

    it('rounds an oblique heading to the nearest quarter', () => {
        expect(
            viewForStation({ ...stage, headingDegrees: 100 }, frame, null)
                .orientation.quarterTurns,
        ).toBe(3);
        expect(
            viewForStation({ ...stage, headingDegrees: 350 }, frame, null)
                .orientation.quarterTurns,
        ).toBe(0);
    });
});

describe('viewForPreset', () => {
    it('is the saved turn, pan and zoom', () => {
        expect(
            viewForPreset({ quarterTurns: 3, panX: 2000, panY: 1500, zoom: 2 }),
        ).toEqual({
            orientation: { quarterTurns: 3 },
            view: { panX: 2000, panY: 1500, zoom: 2 },
        });
    });

    it("holds a zoom outside the scene's limits to them and drops nonsense", () => {
        expect(
            viewForPreset({ quarterTurns: 0, panX: 0, panY: 0, zoom: 500 }).view
                ?.zoom,
        ).toBe(8);
        expect(
            viewForPreset({ quarterTurns: 0, panX: 0, panY: 0, zoom: 0.001 })
                .view?.zoom,
        ).toBe(0.05);
        expect(
            viewForPreset({
                quarterTurns: 0,
                panX: Number.NaN,
                panY: 0,
                zoom: 1,
            }).view,
        ).toBeNull();
    });

    it('normalises a turn from the outside', () => {
        expect(
            viewForPreset({ quarterTurns: 5, panX: 0, panY: 0, zoom: 1 })
                .orientation.quarterTurns,
        ).toBe(1);
    });
});

describe('sanitizeView / sameView', () => {
    it('rounds the pan to whole millimetres', () => {
        expect(sanitizeView({ panX: 10.4, panY: -3.6, zoom: 1 })).toEqual({
            panX: 10,
            panY: -4,
            zoom: 1,
        });
    });

    it('treats views the eye cannot tell apart as the same, and null only as null', () => {
        const view = { panX: 100, panY: 100, zoom: 1 };

        expect(sameView(view, { panX: 100.4, panY: 99.6, zoom: 1.0004 })).toBe(
            true,
        );
        expect(sameView(view, { panX: 101, panY: 100, zoom: 1 })).toBe(false);
        expect(sameView(view, { panX: 100.5, panY: 100, zoom: 1 })).toBe(true);
        expect(sameView(view, { panX: 100, panY: 100, zoom: 1.01 })).toBe(
            false,
        );
        expect(sameView(null, null)).toBe(true);
        expect(sameView(view, null)).toBe(false);
    });
});
