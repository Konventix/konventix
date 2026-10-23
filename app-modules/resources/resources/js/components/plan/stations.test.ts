import { describe, expect, it } from 'vitest';
import { elementIndex } from './geometry';
import {
    absoluteRotation,
    arrowPath,
    headingDirection,
    headingVector,
    labelSide,
    normalizeHeading,
    rotationForHeading,
    STATION_RADIUS_MM,
    stationHeading,
} from './stations';

type Element = Konventix.Resources.Data.PlanElementData;

function element(
    overrides: Partial<Element> & Pick<Element, 'id' | 'kind'>,
): Element {
    return {
        parentId: null,
        ref: null,
        label: null,
        layer: 'default',
        x: 0,
        y: 0,
        rotation: 0,
        shape: {
            type: 'point',
            w: null,
            h: null,
            radius: STATION_RADIUS_MM,
            rx: null,
            ry: null,
            points: null,
        },
        locked: false,
        originId: null,
        token: null,
        layout: null,
        labelSchema: null,
        resourceTypeId: null,
        accessible: false,
        detached: false,
        blocked: false,
        seatRowId: null,
        fixtureType: null,
        text: null,
        fontSizeMm: null,
        stationType: null,
        active: null,
        ...overrides,
    };
}

describe('normalizeHeading', () => {
    it.each([
        [0, 0],
        [90, 90],
        [360, 0],
        [450, 90],
        [-90, 270],
        [-0.001, 0],
        [359.999, 0],
        [12.3456, 12.35],
        [-0, 0],
    ])('wraps %f into %f', (given, expected) => {
        expect(normalizeHeading(given)).toBe(expected);
    });
});

describe('stationHeading', () => {
    it('is the own rotation for a station at the root', () => {
        const station = element({ id: 's', kind: 'station', rotation: 270 });

        expect(
            stationHeading(
                station,
                elementIndex({
                    schema: 'konventix.plan/v1',
                    seatRows: [],
                    elements: [station],
                }),
            ),
        ).toBe(270);
    });

    it('adds the rotation of every ancestor, like the backend projection', () => {
        const outer = element({ id: 'o', kind: 'zone', rotation: 90 });
        const inner = element({
            id: 'i',
            kind: 'zone',
            parentId: 'o',
            rotation: 200,
        });
        const station = element({
            id: 's',
            kind: 'station',
            parentId: 'i',
            rotation: 45,
        });
        const index = elementIndex({
            schema: 'konventix.plan/v1',
            seatRows: [],
            elements: [outer, inner, station],
        });

        expect(absoluteRotation(station, index)).toBe(335);
        expect(stationHeading(station, index)).toBe(335);

        const wrapped = element({
            id: 's2',
            kind: 'station',
            parentId: 'i',
            rotation: 90,
        });
        const index2 = elementIndex({
            schema: 'konventix.plan/v1',
            seatRows: [],
            elements: [outer, inner, wrapped],
        });

        expect(stationHeading(wrapped, index2)).toBe(20);
    });

    it('does not hang on a cyclic parent chain', () => {
        const a = element({
            id: 'a',
            kind: 'zone',
            parentId: 'b',
            rotation: 10,
        });
        const b = element({
            id: 'b',
            kind: 'zone',
            parentId: 'a',
            rotation: 20,
        });
        const station = element({
            id: 's',
            kind: 'station',
            parentId: 'a',
            rotation: 5,
        });
        const index = elementIndex({
            schema: 'konventix.plan/v1',
            seatRows: [],
            elements: [a, b, station],
        });

        expect(stationHeading(station, index)).toBe(35);
    });
});

describe('headingVector', () => {
    it('points up at 0, right at 90, down at 180 and left at 270 in the Y-down plan', () => {
        expect(headingVector(0)).toEqual({ x: 0, y: -1 });
        expect(headingVector(90)).toEqual({ x: 1, y: 0 });
        expect(headingVector(180)).toEqual({ x: 0, y: 1 });
        expect(headingVector(270)).toEqual({ x: -1, y: 0 });
    });

    it('agrees with SVG rotate() applied to an arrow that points up', () => {
        // rotate(deg) maps (x, y) to (x cos - y sin, x sin + y cos).
        const deg = 135;
        const rad = (deg * Math.PI) / 180;
        const up = { x: 0, y: -1 };
        const rotated = {
            x: up.x * Math.cos(rad) - up.y * Math.sin(rad),
            y: up.x * Math.sin(rad) + up.y * Math.cos(rad),
        };
        const vector = headingVector(deg);

        expect(vector.x).toBeCloseTo(rotated.x, 5);
        expect(vector.y).toBeCloseTo(rotated.y, 5);
    });
});

describe('headingDirection', () => {
    it.each([
        [0, 'up'],
        [22, 'up'],
        [23, 'up-right'],
        [90, 'right'],
        [135, 'down-right'],
        [180, 'down'],
        [225, 'down-left'],
        [270, 'left'],
        [315, 'up-left'],
        [338, 'up'],
        [360, 'up'],
        [-90, 'left'],
    ])('names %f as %s', (heading, expected) => {
        expect(headingDirection(heading)).toBe(expected);
    });
});

describe('arrowPath', () => {
    it('is a triangle above the disc, pointing up', () => {
        expect(arrowPath(400)).toBe('M 0 -760 L 180 -460 L -180 -460 Z');
    });
});

describe('rotationForHeading', () => {
    it('is the heading itself at the root', () => {
        const station = element({ id: 's', kind: 'station', rotation: 10 });
        const index = elementIndex({
            schema: 'konventix.plan/v1',
            seatRows: [],
            elements: [station],
        });

        expect(rotationForHeading(station, index, 180)).toBe(180);
    });

    it('takes the rotation of the ancestors off, so the world heading comes out as asked', () => {
        const zone = element({ id: 'z', kind: 'zone', rotation: 90 });
        const station = element({
            id: 's',
            kind: 'station',
            parentId: 'z',
            rotation: 0,
        });
        const index = elementIndex({
            schema: 'konventix.plan/v1',
            seatRows: [],
            elements: [zone, station],
        });

        const own = rotationForHeading(station, index, 0);

        expect(own).toBe(270);
        expect(stationHeading({ ...station, rotation: own }, index)).toBe(0);
    });
});

describe('labelSide', () => {
    it.each([
        [0, 0, 'below'],
        [90, 0, 'below'],
        [270, 0, 'below'],
        [180, 0, 'above'],
        [110, 0, 'below'],
        [135, 0, 'above'],
        [0, 2, 'above'],
        [0, 1, 'below'],
        [90, 1, 'above'],
        [270, 3, 'above'],
    ])(
        'with heading %f and %i quarter turns the name goes %s',
        (heading, turns, expected) => {
            expect(labelSide(heading, turns)).toBe(expected);
        },
    );
});
