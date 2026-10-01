import { describe, expect, it } from 'vitest';
import {
    DEFAULT_FONT_STACK,
    fontVariables,
    fontWeightDescriptor,
} from './themeFonts';

describe('fontWeightDescriptor', () => {
    it('writes one weight as itself and several as a range', () => {
        expect(fontWeightDescriptor([400])).toBe('400');
        expect(fontWeightDescriptor([700, 400, 400])).toBe('400 700');
    });

    it('falls back to the normal weight when nothing usable is given', () => {
        expect(fontWeightDescriptor([])).toBe('400');
        expect(fontWeightDescriptor([1000])).toBe('400');
    });
});

describe('fontVariables', () => {
    it('declares nothing for the platform font', () => {
        expect(fontVariables({ heading: null, body: null })).toEqual({});
    });

    it('points the body at the family with the platform stack behind it, and headings at the body', () => {
        // Derivation: a pane cannot rely on the root's `--heading-font:
        // var(--body-font)` — that was resolved against the root's body font.
        expect(fontVariables({ heading: null, body: 'VT323' })).toEqual({
            '--body-font': `"VT323", ${DEFAULT_FONT_STACK}`,
            '--heading-font': 'var(--body-font)',
        });
    });

    it('gives headings their own family in front of the body font', () => {
        expect(
            fontVariables({ heading: 'Press Start 2P', body: null }),
        ).toEqual({
            '--heading-font': '"Press Start 2P", var(--body-font)',
        });
    });
});
