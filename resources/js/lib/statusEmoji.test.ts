import { describe, expect, it } from 'vitest';
import { emojiFromSelection, isSingleEmoji, pickerTheme } from './statusEmoji';

/**
 * #110: the status emoji is picked, not typed. These are the rules the picker
 * wrapper applies before the value reaches the form — they mirror
 * `ProfileUpdateData` (exactly one grapheme, never a lone ASCII character),
 * so a pick the server would refuse is never offered back to it.
 */
describe('isSingleEmoji', () => {
    it('accepts one emoji, including joined and keycap sequences', () => {
        expect(isSingleEmoji('🚀')).toBe(true);
        expect(isSingleEmoji('👨‍👩‍👧')).toBe(true);
        expect(isSingleEmoji('1️⃣')).toBe(true);
    });

    it('refuses nothing, two emoji, and a single ASCII character', () => {
        expect(isSingleEmoji('')).toBe(false);
        expect(isSingleEmoji('🚀🚀')).toBe(false);
        expect(isSingleEmoji('a')).toBe(false);
        expect(isSingleEmoji('1')).toBe(false);
    });
});

describe('emojiFromSelection', () => {
    it('takes the native character of a pick', () => {
        expect(emojiFromSelection({ i: '😀' })).toBe('😀');
    });

    it('drops a pick that carries no usable character', () => {
        expect(emojiFromSelection({ i: 'ab' })).toBeNull();
        expect(emojiFromSelection({})).toBeNull();
        expect(emojiFromSelection(null)).toBeNull();
        expect(emojiFromSelection(undefined)).toBeNull();
    });
});

describe('pickerTheme', () => {
    it('follows the document class, not the operating system', () => {
        expect(
            pickerTheme({ classList: { contains: (name) => name === 'dark' } }),
        ).toBe('dark');
        expect(pickerTheme({ classList: { contains: () => false } })).toBe(
            'light',
        );
    });
});
