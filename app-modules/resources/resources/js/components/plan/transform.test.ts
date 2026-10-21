import { describe, expect, it } from 'vitest';
import type { Orientation, Point, QuarterTurns } from './transform';
import {
    ABSOLUTE_MIN_ZOOM,
    FIT_PADDING,
    IDENTITY_ORIENTATION,
    counterRotation,
    fitToBbox,
    fitZoom,
    minZoomFor,
    normalizeQuarterTurns,
    orientationDegrees,
    orientationOf,
    orientedViewport,
    panFrom,
    pinch,
    rotateOrientation,
    rotateVector,
    rotatedExtent,
    svgToWorld,
    unrotateVector,
    worldToSvg,
    worldTransform,
    zoomAt,
} from './transform';

const viewport = { width: 10000, height: 6000 };

describe('worldTransform', () => {
    it('is the identity at zoom 1 with the pan on the viewport centre', () => {
        expect(
            worldTransform({ panX: 5000, panY: 3000, zoom: 1 }, viewport),
        ).toBe('translate(0 0) scale(1)');
    });

    it('agrees with worldToSvg and svgToWorld in both directions', () => {
        const view = { panX: 1234, panY: 567, zoom: 2.5 };
        const world = { x: 4321, y: 765 };
        const svg = worldToSvg(world, view, viewport);

        expect(svg).toEqual({
            x: (4321 - 1234) * 2.5 + 5000,
            y: (765 - 567) * 2.5 + 3000,
        });
        expect(svgToWorld(svg, view, viewport)).toEqual(world);
    });
});

describe('panFrom', () => {
    it('moves the pan against the pointer, divided by the zoom captured at pointer-down', () => {
        // LanCore EditorCanvas.vue:421-467: the delta is taken in raw SVG
        // coordinates and divided by a zoom snapshot, never re-read from
        // the view being mutated — that feedback loop is the jitter bug.
        const pan = panFrom(
            { x: 100, y: 100 },
            { x: 160, y: 70 },
            { x: 1000, y: 1000 },
            2,
        );

        expect(pan).toEqual({ x: 970, y: 1015 });
    });
});

describe('zoomAt', () => {
    it('keeps the world point under the cursor fixed on screen', () => {
        const view = { panX: 5000, panY: 3000, zoom: 1 };
        const anchor = { x: 8000, y: 1000 };
        const before = worldToSvg(anchor, view, viewport);
        const zoomed = zoomAt(view, anchor, 1.1, ABSOLUTE_MIN_ZOOM);
        const after = worldToSvg(anchor, zoomed, viewport);

        expect(zoomed.zoom).toBeCloseTo(1.1);
        expect(after.x).toBeCloseTo(before.x);
        expect(after.y).toBeCloseTo(before.y);
    });

    it('returns the same view when the clamp swallows the step', () => {
        const view = { panX: 5000, panY: 3000, zoom: 0.5 };

        expect(zoomAt(view, { x: 0, y: 0 }, 0.9, 0.5)).toBe(view);
    });
});

describe('minZoomFor and fitToBbox', () => {
    const bbox = { minX: 0, minY: 0, maxX: 20000, maxY: 6000 };

    it('derives the minimum zoom from the content extent, capped at 1', () => {
        // 20000 mm wide with 1.2 padding into a 10000-unit viewport.
        expect(minZoomFor(bbox, viewport)).toBeCloseTo(10000 / 24000);
        expect(
            minZoomFor({ minX: 0, minY: 0, maxX: 10, maxY: 10 }, viewport),
        ).toBe(1);
        expect(minZoomFor(null, viewport)).toBe(ABSOLUTE_MIN_ZOOM);
    });

    it('centres the bbox and fits it with padding', () => {
        const view = fitToBbox(bbox, viewport);

        expect(view.panX).toBe(10000);
        expect(view.panY).toBe(3000);
        expect(view.zoom).toBeCloseTo(10000 / 24000);
    });
});

describe('pinch', () => {
    it('scales by the finger distance ratio and keeps the start midpoint under the new midpoint', () => {
        const start = { panX: 5000, panY: 3000, zoom: 1 };
        const a0 = { x: 4000, y: 3000 };
        const b0 = { x: 6000, y: 3000 };
        const a1 = { x: 3500, y: 3200 };
        const b1 = { x: 7500, y: 3200 };
        const worldAtStartMid = svgToWorld(
            { x: 5000, y: 3000 },
            start,
            viewport,
        );

        const view = pinch(start, a0, b0, a1, b1, viewport, ABSOLUTE_MIN_ZOOM);
        const nowMid = worldToSvg(worldAtStartMid, view, viewport);

        expect(view.zoom).toBeCloseTo(2);
        expect(nowMid.x).toBeCloseTo(5500);
        expect(nowMid.y).toBeCloseTo(3200);
    });

    it('does nothing when the fingers started on the same point', () => {
        const start = { panX: 1, panY: 2, zoom: 3 };

        expect(
            pinch(
                start,
                { x: 1, y: 1 },
                { x: 1, y: 1 },
                { x: 0, y: 0 },
                { x: 9, y: 9 },
                viewport,
                0.05,
            ),
        ).toBe(start);
    });
});

/**
 * D-RES-02: the orientation is one more factor of the one world transform.
 * Every test below runs for all four turns, against the viewBox the scene
 * would render (`orientedViewport`: width and height swap for 90° and 270°).
 */
const turns: QuarterTurns[] = [0, 1, 2, 3];
const page = { width: 12000, height: 6000 };

function viewportFor(quarterTurns: QuarterTurns) {
    return orientedViewport(page, { quarterTurns });
}

/** Applies the `matrix(a b c d e f)` string `worldTransform` returns to a point. */
function applyMatrix(transform: string, point: Point): Point {
    const match = /^matrix\((.+)\)$/.exec(transform);

    if (match === null) {
        throw new Error(`not a matrix: ${transform}`);
    }

    const [a, b, c, d, e, f] = match[1].split(' ').map(Number);

    return {
        x: a * point.x + c * point.y + e,
        y: b * point.x + d * point.y + f,
    };
}

function expectPoint(actual: Point, expected: Point, digits = 6): void {
    expect(actual.x).toBeCloseTo(expected.x, digits);
    expect(actual.y).toBeCloseTo(expected.y, digits);
}

describe('orientation values', () => {
    it('wraps any number of quarter turns, negative ones included, into 0..3', () => {
        expect(normalizeQuarterTurns(4)).toBe(0);
        expect(normalizeQuarterTurns(-1)).toBe(3);
        expect(normalizeQuarterTurns(-5)).toBe(3);
        expect(normalizeQuarterTurns(6)).toBe(2);
        expect(normalizeQuarterTurns(Number.NaN)).toBe(0);
    });

    it('turns clockwise for a positive step and counter-clockwise for a negative one', () => {
        expect(rotateOrientation(IDENTITY_ORIENTATION, 1)).toEqual({
            quarterTurns: 1,
        });
        expect(rotateOrientation(IDENTITY_ORIENTATION, -1)).toEqual({
            quarterTurns: 3,
        });
        expect(rotateOrientation({ quarterTurns: 3 }, 1)).toEqual({
            quarterTurns: 0,
        });
        expect(orientationOf(2)).toEqual({ quarterTurns: 2 });
    });

    it('hands back the one shared identity for a full turn', () => {
        expect(orientationOf(4)).toBe(IDENTITY_ORIENTATION);
        expect(rotateOrientation({ quarterTurns: 3 }, 1)).toBe(
            IDENTITY_ORIENTATION,
        );
    });

    it('names the clockwise angle in degrees', () => {
        expect(
            turns.map((q) => orientationDegrees({ quarterTurns: q })),
        ).toEqual([0, 90, 180, 270]);
    });

    it('turns a vector exactly: right points down after a clockwise quarter turn on a y-down screen', () => {
        expect(rotateVector({ x: 1, y: 0 }, { quarterTurns: 1 })).toEqual({
            x: 0,
            y: 1,
        });
        expect(rotateVector({ x: 1, y: 0 }, { quarterTurns: 2 })).toEqual({
            x: -1,
            y: 0,
        });
        expect(rotateVector({ x: 1, y: 0 }, { quarterTurns: 3 })).toEqual({
            x: 0,
            y: -1,
        });
        expect(rotateVector({ x: 3, y: 4 }, IDENTITY_ORIENTATION)).toEqual({
            x: 3,
            y: 4,
        });
    });

    it('un-turns what it turned, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const v = { x: 1234, y: -567 };

            expect(unrotateVector(rotateVector(v, o), o)).toEqual(v);
            expect(rotateVector(unrotateVector(v, o), o)).toEqual(v);
        }
    });

    it('swaps the viewBox for 90° and 270° only, and returns the page itself otherwise', () => {
        expect(orientedViewport(page, { quarterTurns: 0 })).toBe(page);
        expect(orientedViewport(page, { quarterTurns: 2 })).toBe(page);
        expect(orientedViewport(page, { quarterTurns: 1 })).toEqual({
            width: 6000,
            height: 12000,
        });
        expect(orientedViewport(page, { quarterTurns: 3 })).toEqual({
            width: 6000,
            height: 12000,
        });
    });

    it('swaps a box extent for an odd number of quarter turns', () => {
        const box = { minX: 100, minY: 200, maxX: 4100, maxY: 1200 };

        expect(rotatedExtent(box, { quarterTurns: 0 })).toEqual({
            width: 4000,
            height: 1000,
        });
        expect(rotatedExtent(box, { quarterTurns: 1 })).toEqual({
            width: 1000,
            height: 4000,
        });
        expect(rotatedExtent(box, { quarterTurns: 2 })).toEqual({
            width: 4000,
            height: 1000,
        });
    });
});

describe('worldTransform under an orientation', () => {
    const view = { panX: 1234, panY: 567, zoom: 2.5 };

    it('keeps the identity string byte for byte, with or without an explicit identity', () => {
        const expected = `translate(${6000 - 1234 * 2.5} ${3000 - 567 * 2.5}) scale(2.5)`;

        expect(worldTransform(view, page)).toBe(expected);
        expect(worldTransform(view, page, IDENTITY_ORIENTATION)).toBe(expected);
        expect(worldTransform(view, page, { quarterTurns: 0 })).toBe(expected);
    });

    it('writes a turn as one exact matrix of R times the zoom', () => {
        // c = (3000, 6000) for the swapped viewBox; svg = R (world - pan) 2.5 + c.
        expect(worldTransform(view, viewportFor(1), { quarterTurns: 1 })).toBe(
            `matrix(0 2.5 -2.5 0 ${3000 + 567 * 2.5} ${6000 - 1234 * 2.5})`,
        );
        expect(worldTransform(view, viewportFor(2), { quarterTurns: 2 })).toBe(
            `matrix(-2.5 0 0 -2.5 ${6000 + 1234 * 2.5} ${3000 + 567 * 2.5})`,
        );
        expect(worldTransform(view, viewportFor(3), { quarterTurns: 3 })).toBe(
            `matrix(0 -2.5 2.5 0 ${3000 - 567 * 2.5} ${6000 + 1234 * 2.5})`,
        );
    });

    it('is the same map as worldToSvg for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const transform = worldTransform(view, viewport, o);

            for (const world of [
                { x: 0, y: 0 },
                { x: 4321, y: 765 },
                { x: 11999, y: 5999 },
            ]) {
                const svg = worldToSvg(world, view, viewport, o);

                if (quarterTurns === 0) {
                    expect(transform).toMatch(/^translate\(/);
                } else {
                    expectPoint(applyMatrix(transform, world), svg);
                }
            }
        }
    });

    it('puts the pan at the viewBox centre for every turn: the pivot is the view centre', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);

            expect(
                worldToSvg({ x: view.panX, y: view.panY }, view, viewport, o),
            ).toEqual({ x: viewport.width / 2, y: viewport.height / 2 });
        }
    });

    it('never prints a negative zero into the string', () => {
        const centred = { panX: 0, panY: 0, zoom: 1 };

        for (const quarterTurns of [1, 2, 3] as const) {
            const o = { quarterTurns };

            expect(
                worldTransform(centred, { width: 0, height: 0 }, o),
            ).not.toContain('-0 ');
        }
    });
});

describe('worldToSvg and svgToWorld under an orientation', () => {
    it('round-trips every point through every turn and several views', () => {
        const views = [
            { panX: 6000, panY: 3000, zoom: 1 },
            { panX: 1234, panY: 567, zoom: 2.5 },
            { panX: -800, panY: 9100, zoom: 0.05 },
        ];
        const points = [
            { x: 0, y: 0 },
            { x: 4321, y: 765 },
            { x: 12000, y: 6000 },
            { x: -250, y: 7777 },
        ];

        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);

            for (const view of views) {
                for (const world of points) {
                    expectPoint(
                        svgToWorld(
                            worldToSvg(world, view, viewport, o),
                            view,
                            viewport,
                            o,
                        ),
                        world,
                    );
                    expectPoint(
                        worldToSvg(
                            svgToWorld(world, view, viewport, o),
                            view,
                            viewport,
                            o,
                        ),
                        world,
                    );
                }
            }
        }
    });

    it('is the identity map without an orientation argument', () => {
        const view = { panX: 1234, panY: 567, zoom: 2.5 };
        const world = { x: 4321, y: 765 };

        expect(worldToSvg(world, view, page)).toEqual(
            worldToSvg(world, view, page, IDENTITY_ORIENTATION),
        );
        expect(svgToWorld({ x: 10, y: 20 }, view, page)).toEqual(
            svgToWorld({ x: 10, y: 20 }, view, page, IDENTITY_ORIENTATION),
        );
    });

    it('sends the plan to where a turn says it goes: a point right of the pan lands below the centre after a quarter turn', () => {
        const view = { panX: 1000, panY: 1000, zoom: 1 };
        const right = { x: 1500, y: 1000 };
        const centre = (q: QuarterTurns) => ({
            x: viewportFor(q).width / 2,
            y: viewportFor(q).height / 2,
        });

        expectPoint(
            worldToSvg(right, view, viewportFor(1), { quarterTurns: 1 }),
            {
                x: centre(1).x,
                y: centre(1).y + 500,
            },
        );
        expectPoint(
            worldToSvg(right, view, viewportFor(2), { quarterTurns: 2 }),
            {
                x: centre(2).x - 500,
                y: centre(2).y,
            },
        );
        expectPoint(
            worldToSvg(right, view, viewportFor(3), { quarterTurns: 3 }),
            {
                x: centre(3).x,
                y: centre(3).y - 500,
            },
        );
    });
});

describe('panFrom under an orientation', () => {
    it('is unchanged without one', () => {
        expect(
            panFrom(
                { x: 100, y: 100 },
                { x: 160, y: 70 },
                { x: 1000, y: 1000 },
                2,
            ),
        ).toEqual(
            panFrom(
                { x: 100, y: 100 },
                { x: 160, y: 70 },
                { x: 1000, y: 1000 },
                2,
                IDENTITY_ORIENTATION,
            ),
        );
    });

    it('carries a screen drag into the plan with the inverse turn', () => {
        // A 60-right, 30-up drag at zoom 2: the plan content follows the
        // finger, so the pan (the world point at the centre) moves the other
        // way — through R⁻¹ of the screen delta.
        const args = [
            { x: 100, y: 100 },
            { x: 160, y: 70 },
            { x: 1000, y: 1000 },
            2,
        ] as const;

        expect(panFrom(...args, { quarterTurns: 0 })).toEqual({
            x: 970,
            y: 1015,
        });
        // 90° cw: screen right is plan up, screen up is plan left.
        expect(panFrom(...args, { quarterTurns: 1 })).toEqual({
            x: 1015,
            y: 1030,
        });
        // 180°: both axes flip.
        expect(panFrom(...args, { quarterTurns: 2 })).toEqual({
            x: 1030,
            y: 985,
        });
        // 270°: screen right is plan down, screen up is plan right.
        expect(panFrom(...args, { quarterTurns: 3 })).toEqual({
            x: 985,
            y: 970,
        });
    });

    it('keeps the plan point under the finger under it, for every turn', () => {
        const start = { panX: 4000, panY: 2500, zoom: 1.7 };

        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const down = { x: 2100, y: 1900 };
            const now = { x: 2390, y: 1650 };
            const grabbed = svgToWorld(down, start, viewport, o);
            const pan = panFrom(
                down,
                now,
                { x: start.panX, y: start.panY },
                start.zoom,
                o,
            );
            const after = { panX: pan.x, panY: pan.y, zoom: start.zoom };

            expectPoint(worldToSvg(grabbed, after, viewport, o), now);
        }
    });
});

describe('zoomAt under an orientation', () => {
    it('keeps the world anchor under the cursor for every turn: the step is world-space', () => {
        const view = { panX: 6000, panY: 3000, zoom: 1 };
        const anchor = { x: 9000, y: 1000 };

        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const zoomed = zoomAt(view, anchor, 1.25, ABSOLUTE_MIN_ZOOM);

            expectPoint(
                worldToSvg(anchor, zoomed, viewport, o),
                worldToSvg(anchor, view, viewport, o),
            );
        }
    });
});

describe('pinch under an orientation', () => {
    it('scales by the finger distance and keeps the start midpoint under the new midpoint, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const start = { panX: 5000, panY: 2000, zoom: 1 };
            const a0 = { x: 1000, y: 2000 };
            const b0 = { x: 2000, y: 2000 };
            const a1 = { x: 700, y: 2300 };
            const b1 = { x: 2700, y: 2300 };
            const grabbed = svgToWorld(
                { x: 1500, y: 2000 },
                start,
                viewport,
                o,
            );

            const view = pinch(
                start,
                a0,
                b0,
                a1,
                b1,
                viewport,
                ABSOLUTE_MIN_ZOOM,
                8,
                o,
            );

            expect(view.zoom).toBeCloseTo(2);
            expectPoint(worldToSvg(grabbed, view, viewport, o), {
                x: 1700,
                y: 2300,
            });
        }
    });

    it('is unchanged without an orientation', () => {
        const start = { panX: 5000, panY: 3000, zoom: 1 };
        const args = [
            start,
            { x: 4000, y: 3000 },
            { x: 6000, y: 3000 },
            { x: 3500, y: 3200 },
            { x: 7500, y: 3200 },
            page,
            ABSOLUTE_MIN_ZOOM,
        ] as const;

        expect(pinch(...args)).toEqual(pinch(...args, 8, IDENTITY_ORIENTATION));
    });
});

describe('fit under an orientation', () => {
    // A wide plan on a wide page: the case where forgetting to rotate the
    // bbox at 90° would fit the wrong axis into the swapped viewBox.
    const bbox = { minX: 1000, minY: 500, maxX: 9000, maxY: 2500 };

    it('fits the rotated extent into the swapped viewBox: the same zoom as unturned, for every turn', () => {
        const unturned = fitZoom(bbox, page);

        for (const quarterTurns of turns) {
            expect(
                fitZoom(bbox, viewportFor(quarterTurns), FIT_PADDING, {
                    quarterTurns,
                }),
            ).toBeCloseTo(unturned);
        }
    });

    it('would fit the wrong axis with the swapped viewBox and the unrotated extent', () => {
        expect(fitZoom(bbox, viewportFor(1))).not.toBeCloseTo(
            fitZoom(bbox, page),
        );
    });

    it('centres the bbox on the viewBox and keeps all of it inside, with padding, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const view = fitToBbox(bbox, viewport, { orientation: o });
            const corners = [
                { x: bbox.minX, y: bbox.minY },
                { x: bbox.maxX, y: bbox.minY },
                { x: bbox.maxX, y: bbox.maxY },
                { x: bbox.minX, y: bbox.maxY },
            ].map((corner) => worldToSvg(corner, view, viewport, o));
            const xs = corners.map((corner) => corner.x);
            const ys = corners.map((corner) => corner.y);

            expect(view.panX).toBe(5000);
            expect(view.panY).toBe(1500);
            expect(Math.min(...xs)).toBeGreaterThanOrEqual(0);
            expect(Math.max(...xs)).toBeLessThanOrEqual(viewport.width);
            expect(Math.min(...ys)).toBeGreaterThanOrEqual(0);
            expect(Math.max(...ys)).toBeLessThanOrEqual(viewport.height);
            expect((Math.min(...xs) + Math.max(...xs)) / 2).toBeCloseTo(
                viewport.width / 2,
            );
            expect((Math.min(...ys) + Math.max(...ys)) / 2).toBeCloseTo(
                viewport.height / 2,
            );
            // The limiting axis touches the padding exactly.
            const slackX = viewport.width - (Math.max(...xs) - Math.min(...xs));
            const slackY =
                viewport.height - (Math.max(...ys) - Math.min(...ys));

            expect(
                Math.min(slackX / viewport.width, slackY / viewport.height),
            ).toBeCloseTo(1 - 1 / FIT_PADDING);
        }
    });

    it('gives the same minimum zoom for every turn and the unturned plan', () => {
        const unturned = minZoomFor(bbox, page);

        for (const quarterTurns of turns) {
            expect(
                minZoomFor(bbox, viewportFor(quarterTurns), FIT_PADDING, {
                    quarterTurns,
                }),
            ).toBeCloseTo(unturned);
        }

        expect(
            minZoomFor(null, viewportFor(1), FIT_PADDING, { quarterTurns: 1 }),
        ).toBe(ABSOLUTE_MIN_ZOOM);
    });

    it('leaves fit and minimum zoom as they were without an orientation', () => {
        expect(fitToBbox(bbox, page)).toEqual(
            fitToBbox(bbox, page, { orientation: IDENTITY_ORIENTATION }),
        );
        expect(minZoomFor(bbox, page)).toBe(
            minZoomFor(bbox, page, FIT_PADDING, IDENTITY_ORIENTATION),
        );
    });
});

describe('counterRotation', () => {
    it('is no attribute at all for the identity', () => {
        expect(
            counterRotation({ x: 100, y: 200 }, IDENTITY_ORIENTATION),
        ).toBeUndefined();
    });

    it('stands a label upright on its anchor: the composed map is the zoom alone, anchored where the plan puts the anchor', () => {
        const view = { panX: 1234, panY: 567, zoom: 2 };
        const anchor = { x: 4321, y: 765 };

        for (const quarterTurns of [1, 2, 3] as const) {
            const o: Orientation = { quarterTurns };
            const viewport = viewportFor(quarterTurns);
            const world = worldTransform(view, viewport, o);
            const label = counterRotation(anchor, o);

            expect(label).toBeDefined();

            // A label-local point: where the world transform sends it after
            // the counter-rotation is anchor-on-screen plus the local offset
            // times the zoom, unrotated — text that reads horizontally.
            const local = { x: 300, y: -120 };
            const inWorld = applyMatrix(label as string, local);
            const onScreen = applyMatrix(world, inWorld);
            const anchorOnScreen = worldToSvg(anchor, view, viewport, o);

            expectPoint(onScreen, {
                x: anchorOnScreen.x + local.x * view.zoom,
                y: anchorOnScreen.y + local.y * view.zoom,
            });
        }
    });
});
