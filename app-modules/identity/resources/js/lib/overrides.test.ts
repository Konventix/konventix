import { describe, expect, it } from 'vitest';
import {
    blankToNull,
    exceedsLimit,
    resolveOverride,
    turnsOff,
} from './overrides';

/**
 * #533: the console's arithmetic of "configuration default, override".
 * Shared with the console OIDC page (sub-project B).
 */
describe('overrides', () => {
    it('resolves a stored value before the inherited one', () => {
        expect(resolveOverride(null, true)).toBe(true);
        expect(resolveOverride(false, true)).toBe(false);
        expect(resolveOverride(true, false)).toBe(true);
    });

    it('notices only a change from on to off', () => {
        expect(turnsOff(null, true, false)).toBe(true);
        expect(turnsOff(true, false, null)).toBe(true);
        expect(turnsOff(null, false, false)).toBe(false);
        expect(turnsOff(false, true, null)).toBe(false);
        expect(turnsOff(null, true, true)).toBe(false);
    });

    it('warns only above a limit that exists', () => {
        expect(exceedsLimit(['a', 'b'], 2)).toBe(false);
        expect(exceedsLimit(['a', 'b', 'c'], 2)).toBe(true);
        expect(exceedsLimit(['a', 'b', 'c'], null)).toBe(false);
    });

    it('sends a blank field as nothing typed', () => {
        expect(blankToNull('')).toBeNull();
        expect(blankToNull('   ')).toBeNull();
        expect(blankToNull(' abc ')).toBe(' abc ');
    });
});
