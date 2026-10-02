import { describe, expect, it } from 'vitest';
import { moveOne, moveSelection } from './reorder';

describe('reorder', () => {
    it('moves a selection as a block to the target index, keeping its order', () => {
        expect(
            moveSelection(['a', 'b', 'c', 'd', 'e'], new Set(['b', 'd']), 0),
        ).toEqual(['b', 'd', 'a', 'c', 'e']);
        expect(
            moveSelection(['a', 'b', 'c', 'd', 'e'], new Set(['a', 'b']), 5),
        ).toEqual(['c', 'd', 'e', 'a', 'b']);
    });

    it('steps one image with the keyboard and stops at the ends', () => {
        expect(moveOne(['a', 'b', 'c'], 'b', -1)).toEqual(['b', 'a', 'c']);
        expect(moveOne(['a', 'b', 'c'], 'a', -1)).toEqual(['a', 'b', 'c']);
        expect(moveOne(['a', 'b', 'c'], 'c', 1)).toEqual(['a', 'b', 'c']);
    });
});
