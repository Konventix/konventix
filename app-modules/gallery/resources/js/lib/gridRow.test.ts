import { describe, expect, it } from 'vitest';
import { columnsFor, rowEndIndex, rowOf } from './gridRow';

describe('gridRow', () => {
    it('fits as many tiles as the width allows, at least one', () => {
        expect(columnsFor(1000, 120, 4)).toBe(8); // 8 × 120 + 7 × 4 = 988
        expect(columnsFor(100, 120, 4)).toBe(1);
        expect(columnsFor(0, 120, 4)).toBe(1);
    });

    it("opens the panel after the last tile of the clicked tile's row", () => {
        expect(rowOf(9, 4)).toBe(2);
        expect(rowEndIndex(9, 4, 30)).toBe(11);
        expect(rowEndIndex(0, 4, 30)).toBe(3);
    });

    it('stops at the last image on a short last row', () => {
        expect(rowEndIndex(28, 4, 30)).toBe(29);
        expect(rowEndIndex(2, 5, 3)).toBe(2);
    });
});
