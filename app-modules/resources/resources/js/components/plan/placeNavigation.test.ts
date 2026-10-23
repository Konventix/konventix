import { describe, expect, it } from 'vitest';
import { directionOfKey, nearestPlaceInDirection } from './placeNavigation';
import { orientationOf } from './transform';

/**
 * Two rows of three seats, 1000 mm apart, and one stray seat off to the side.
 *   a1 a2 a3
 *   b1 b2 b3     s (far right, between the rows)
 */
const place = (id: string, x: number, y: number) => ({
    id,
    center: { x, y },
});
const a = [place('a1', 0, 0), place('a2', 1000, 0), place('a3', 2000, 0)];
const b = [
    place('b1', 0, 1000),
    place('b2', 1000, 1000),
    place('b3', 2000, 1000),
];
const stray = place('s', 6000, 500);
const all = [...a, ...b, stray];

function from(id: string) {
    const found = all.find((candidate) => candidate.id === id);

    if (found === undefined) {
        throw new Error(id);
    }

    return found;
}

describe('nearestPlaceInDirection', () => {
    it('moves along a row and between rows', () => {
        expect(nearestPlaceInDirection(all, from('a1'), 'right')?.id).toBe(
            'a2',
        );
        expect(nearestPlaceInDirection(all, from('a2'), 'left')?.id).toBe('a1');
        expect(nearestPlaceInDirection(all, from('a2'), 'down')?.id).toBe('b2');
        expect(nearestPlaceInDirection(all, from('b3'), 'up')?.id).toBe('a3');
    });

    it('prefers the seat straight ahead to a nearer one off to the side', () => {
        const crowded = [
            place('from', 0, 0),
            place('below', 40, 1000),
            place('beside', 500, 400),
        ];

        expect(nearestPlaceInDirection(crowded, crowded[0], 'down')?.id).toBe(
            'below',
        );
    });

    it('stays put at the edge of the plan', () => {
        expect(nearestPlaceInDirection(all, from('a1'), 'left')).toBeNull();
        expect(nearestPlaceInDirection(all, from('a1'), 'up')).toBeNull();
        expect(nearestPlaceInDirection(all, from('b3'), 'down')).toBeNull();
    });

    it('reaches a seat that is far away when it is the only one in that direction', () => {
        expect(nearestPlaceInDirection(all, from('b3'), 'right')?.id).toBe('s');
    });

    it('follows the plan as the viewer sees it when it is turned', () => {
        // A quarter turn clockwise: what was to the right of a seat is now below it.
        const turned = orientationOf(1);

        expect(
            nearestPlaceInDirection(all, from('a1'), 'down', turned)?.id,
        ).toBe('a2');
        expect(
            nearestPlaceInDirection(all, from('a1'), 'left', turned)?.id,
        ).toBe('b1');
    });
});

describe('directionOfKey', () => {
    it('maps the four arrows and nothing else', () => {
        expect(directionOfKey('ArrowLeft')).toBe('left');
        expect(directionOfKey('ArrowRight')).toBe('right');
        expect(directionOfKey('ArrowUp')).toBe('up');
        expect(directionOfKey('ArrowDown')).toBe('down');
        expect(directionOfKey('Enter')).toBeNull();
        expect(directionOfKey('a')).toBeNull();
    });
});
