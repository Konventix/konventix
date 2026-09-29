import { describe, expect, it } from 'vitest';
import { isNewer } from './boardVersion';

describe('board version', () => {
    it('refetches only for a newer numeric version', () => {
        expect(isNewer(11, 10)).toBe(true);
        expect(isNewer(10, 10)).toBe(false);
        expect(isNewer(9, 10)).toBe(false);
        expect(isNewer('11', 10)).toBe(false);
        expect(isNewer(undefined, 10)).toBe(false);
        expect(isNewer(Number.NaN, 10)).toBe(false);
    });
});
