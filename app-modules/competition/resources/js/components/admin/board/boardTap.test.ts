import { describe, expect, it } from 'vitest';
import { pointerOutcome } from './boardTap';

describe('pointerOutcome', () => {
    it('is none without an active drag session, whatever the delta', () => {
        expect(pointerOutcome(0, false)).toBe('none');
        expect(pointerOutcome(50, false)).toBe('none');
    });

    it('is open for a small movement — a tap', () => {
        expect(pointerOutcome(0, true)).toBe('open');
        expect(pointerOutcome(2, true)).toBe('open');
        expect(pointerOutcome(-2, true)).toBe('open');
    });

    it('is move for a movement of three pixels or more, either direction', () => {
        expect(pointerOutcome(3, true)).toBe('move');
        expect(pointerOutcome(-3, true)).toBe('move');
        expect(pointerOutcome(120, true)).toBe('move');
    });
});
