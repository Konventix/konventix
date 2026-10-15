import { describe, expect, it } from 'vitest';
import { moveDown, moveUp, withId, withoutId } from './order';

/**
 * The event page and the "Sponsors" block editor reorder an id list with
 * up/down, add one at the end and remove one (event sponsors design
 * D-SPO-03). Moves off either end leave the list as it is.
 */
describe('sponsor order helpers', () => {
    const ids = ['a', 'b', 'c'];

    it('moves an id one place up and leaves the first where it is', () => {
        expect(moveUp(ids, 2)).toEqual(['a', 'c', 'b']);
        expect(moveUp(ids, 0)).toEqual(['a', 'b', 'c']);
        expect(moveUp(ids, 7)).toEqual(['a', 'b', 'c']);
    });

    it('moves an id one place down and leaves the last where it is', () => {
        expect(moveDown(ids, 0)).toEqual(['b', 'a', 'c']);
        expect(moveDown(ids, 2)).toEqual(['a', 'b', 'c']);
        expect(moveDown(ids, -1)).toEqual(['a', 'b', 'c']);
    });

    it('adds an id at the end once and removes it everywhere', () => {
        expect(withId(ids, 'd')).toEqual(['a', 'b', 'c', 'd']);
        expect(withId(ids, 'b')).toEqual(['a', 'b', 'c']);
        expect(withoutId(ids, 'b')).toEqual(['a', 'c']);
        expect(withoutId(ids, 'z')).toEqual(['a', 'b', 'c']);
    });

    it('never changes the list it was handed', () => {
        const original = [...ids];

        moveUp(ids, 1);
        moveDown(ids, 1);
        withId(ids, 'd');
        withoutId(ids, 'a');

        expect(ids).toEqual(original);
    });
});
