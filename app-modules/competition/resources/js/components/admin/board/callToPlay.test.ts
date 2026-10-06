import { describe, expect, it } from 'vitest';
import { canCallBlock, canCallRound } from './callToPlay';

describe('call to play', () => {
    it('offers a call only for a round with a match that is not being played yet', () => {
        expect(canCallRound({ callableMatches: 2 })).toBe(true);
        expect(canCallRound({ callableMatches: 0 })).toBe(false);
    });

    it('offers the block-wide call only while some round can be called', () => {
        expect(
            canCallBlock([{ callableMatches: 0 }, { callableMatches: 1 }]),
        ).toBe(true);
        expect(
            canCallBlock([{ callableMatches: 0 }, { callableMatches: 0 }]),
        ).toBe(false);
        expect(canCallBlock([])).toBe(false);
    });
});
