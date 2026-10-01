import { describe, expect, it } from 'vitest';
import { isStaleSelection } from './themeFollow';

/**
 * A selection older than the one the page already wears must never replace
 * it: a restored history page or a cached prefetch carries the props of its
 * time (task 1.7 review, minor 1). A brand reset only ever raises the
 * generation, so "older" is a lower generation.
 */
describe('isStaleSelection', () => {
    it('is never stale before anything was applied', () => {
        expect(isStaleSelection(null, 3)).toBe(false);
    });

    it('is stale for a lower generation', () => {
        expect(isStaleSelection(3, 2)).toBe(true);
    });

    it('is current for the same or a higher generation', () => {
        expect(isStaleSelection(3, 3)).toBe(false);
        expect(isStaleSelection(3, 4)).toBe(false);
    });

    it('is current when the page carries no selection (signed out, other host)', () => {
        expect(isStaleSelection(3, null)).toBe(false);
    });
});
