import { describe, expect, it } from 'vitest';
import {
    CONTAINER_LABEL_MM,
    GLYPH_WIDTH_EM,
    TEXT_MIDDLE_EM,
    annotationFrame,
    containerLabel,
    labelsVisible,
    orientationAnnouncement,
    placeLabel,
    selectionAnnouncement,
    uprightFrame,
} from './labels';
import type { Point } from './transform';
import { IDENTITY_ORIENTATION, worldToSvg } from './transform';

describe('labelsVisible', () => {
    it('hides labels once a 250 mm label would render below 9 px', () => {
        // 0.05 px/mm on screen: 250 mm is 12.5 px at zoom 1, 6.25 px at 0.5.
        expect(labelsVisible(1, 0.05)).toBe(true);
        expect(labelsVisible(0.5, 0.05)).toBe(false);
        expect(labelsVisible(1, 0)).toBe(false);
    });

    it('keeps a 400 mm group or fixture label visible further out than a place label', () => {
        // 400 mm at 0.05 px/mm is 20 px at zoom 1, 10 px at 0.5, 8 px at 0.4.
        expect(CONTAINER_LABEL_MM).toBe(400);
        expect(labelsVisible(0.5, 0.05, CONTAINER_LABEL_MM)).toBe(true);
        expect(labelsVisible(0.5, 0.05)).toBe(false);
        expect(labelsVisible(0.4, 0.05, CONTAINER_LABEL_MM)).toBe(false);
    });
});

describe('containerLabel', () => {
    it('prefers the label, then the ref, then the given fallback', () => {
        expect(containerLabel({ label: 'Row A', ref: 'A' }, 'Group')).toBe(
            'Row A',
        );
        expect(containerLabel({ label: null, ref: 'A' }, 'Group')).toBe('A');
        expect(containerLabel({ label: null, ref: null }, 'Group')).toBe(
            'Group',
        );
    });
});

describe('placeLabel', () => {
    it('prefers the label, then the ref, then nothing', () => {
        expect(placeLabel({ label: 'Seat 1', ref: 'A-01' })).toBe('Seat 1');
        expect(placeLabel({ label: null, ref: 'A-01' })).toBe('A-01');
        expect(placeLabel({ label: null, ref: null })).toBe('');
    });
});

describe('selectionAnnouncement', () => {
    it('says what is selected and how many are allowed', () => {
        expect(selectionAnnouncement([], 1)).toBe(
            'No place selected. You can choose 1 place.',
        );
        expect(selectionAnnouncement([], 2)).toBe(
            'No place selected. You can choose 2 places.',
        );
        expect(selectionAnnouncement(['A-01'], 1)).toBe('Selected A-01.');
        expect(selectionAnnouncement(['A-01'], 2)).toBe(
            'Selected A-01 (1 of 2).',
        );
        expect(selectionAnnouncement(['A-01', 'A-02'], 2)).toBe(
            'Selected A-01, A-02 (2 of 2).',
        );
    });
});

/** Applies a `matrix(a b c d e f)` attribute to a point. */
function applyMatrix(transform: string, point: Point): Point {
    const [a, b, c, d, e, f] = transform
        .replace('matrix(', '')
        .replace(')', '')
        .split(' ')
        .map(Number);

    return {
        x: a * point.x + c * point.y + e,
        y: b * point.x + d * point.y + f,
    };
}

describe('uprightFrame', () => {
    it('is plain x and y with no transform for the identity, as the markup always was', () => {
        expect(
            uprightFrame(
                { x: 1000, y: 2000 },
                { x: 200, y: 500 },
                IDENTITY_ORIENTATION,
            ),
        ).toEqual({ x: 1200, y: 2500, transform: undefined });
    });

    it('puts the offset inside a counter-rotated frame about the anchor for a turn', () => {
        expect(
            uprightFrame(
                { x: 1000, y: 2000 },
                { x: 200, y: 500 },
                { quarterTurns: 2 },
            ),
        ).toEqual({
            x: 200,
            y: 500,
            transform: 'matrix(-1 0 0 -1 1000 2000)',
        });
        expect(
            uprightFrame(
                { x: 1000, y: 2000 },
                { x: 0, y: -100 },
                { quarterTurns: 1 },
            ).transform,
        ).toBe('matrix(0 -1 1 0 1000 2000)');
    });

    it('lands the text origin on screen at the anchor plus the offset, whichever way the plan is turned', () => {
        const view = { panX: 6000, panY: 3000, zoom: 1.5 };
        const anchor = { x: 3000, y: 1000 };
        const offset = { x: 200, y: 500 };

        for (const quarterTurns of [0, 1, 2, 3] as const) {
            const o = { quarterTurns };
            const viewport =
                quarterTurns % 2 === 0
                    ? { width: 12000, height: 6000 }
                    : { width: 6000, height: 12000 };
            const frame = uprightFrame(anchor, offset, o);
            // The text origin in the plan: the frame's matrix applied to (x, y).
            const world =
                frame.transform === undefined
                    ? { x: frame.x, y: frame.y }
                    : applyMatrix(frame.transform, { x: frame.x, y: frame.y });
            const onScreen = worldToSvg(world, view, viewport, o);
            const anchorOnScreen = worldToSvg(anchor, view, viewport, o);

            expect(onScreen.x).toBeCloseTo(
                anchorOnScreen.x + offset.x * view.zoom,
            );
            expect(onScreen.y).toBeCloseTo(
                anchorOnScreen.y + offset.y * view.zoom,
            );
        }
    });
});

describe('annotationFrame', () => {
    const origin = { x: 1000, y: 2000 };

    it('keeps the origin-anchored text of an unturned plan', () => {
        expect(
            annotationFrame(origin, 'Stage', 300, IDENTITY_ORIENTATION),
        ).toEqual({
            x: 1000,
            y: 2000,
            transform: undefined,
            textAnchor: undefined,
        });
    });

    it('centres a turned annotation on the middle of where its text lies in the plan', () => {
        const frame = annotationFrame(origin, 'Stage', 300, {
            quarterTurns: 2,
        });
        const width = 5 * 300 * GLYPH_WIDTH_EM;
        const lift = 300 * TEXT_MIDDLE_EM;

        expect(frame.textAnchor).toBe('middle');
        expect(frame.x).toBe(0);
        expect(frame.y).toBe(lift);
        expect(frame.transform).toBe(
            `matrix(-1 0 0 -1 ${1000 + width / 2} ${2000 - lift})`,
        );
    });
});

describe('orientationAnnouncement', () => {
    it('names the clockwise angle the plan is drawn at', () => {
        expect(orientationAnnouncement({ quarterTurns: 0 })).toBe(
            'View in plan orientation',
        );
        expect(orientationAnnouncement({ quarterTurns: 1 })).toBe(
            'View rotated by 90° clockwise',
        );
        expect(orientationAnnouncement({ quarterTurns: 2 })).toBe(
            'View rotated by 180°',
        );
        expect(orientationAnnouncement({ quarterTurns: 3 })).toBe(
            'View rotated by 90° counter-clockwise',
        );
    });
});
