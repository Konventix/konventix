import { describe, expect, it } from 'vitest';
import { dotWindow, stepSlide } from './dotWindow';

describe('dotWindow', () => {
    it('shows every dot when there are ten or fewer', () => {
        expect(dotWindow(0, 1)).toEqual({ start: 0, end: 0 });
        expect(dotWindow(7, 10)).toEqual({ start: 0, end: 9 });
    });

    it('starts at the beginning while the active dot is near it', () => {
        expect(dotWindow(0, 30)).toEqual({ start: 0, end: 9 });
        expect(dotWindow(4, 30)).toEqual({ start: 0, end: 9 });
    });

    it('slides so the active dot stays inside in the middle', () => {
        expect(dotWindow(15, 30)).toEqual({ start: 10, end: 19 });
        expect(dotWindow(16, 30)).toEqual({ start: 11, end: 20 });
    });

    it('stops at the end', () => {
        expect(dotWindow(29, 30)).toEqual({ start: 20, end: 29 });
        expect(dotWindow(26, 30)).toEqual({ start: 20, end: 29 });
    });

    it('jumps with the active dot and clamps a bad index', () => {
        expect(dotWindow(0, 30)).toEqual({ start: 0, end: 9 });
        expect(dotWindow(29, 30)).toEqual({ start: 20, end: 29 });
        expect(dotWindow(99, 30)).toEqual({ start: 20, end: 29 });
        expect(dotWindow(-3, 30)).toEqual({ start: 0, end: 9 });
        expect(dotWindow(0, 0)).toEqual({ start: 0, end: -1 });
    });
});

describe('stepSlide', () => {
    it('wraps in both directions', () => {
        expect(stepSlide(2, 3, 1)).toBe(0);
        expect(stepSlide(0, 3, -1)).toBe(2);
        expect(stepSlide(1, 3, 1)).toBe(2);
        expect(stepSlide(0, 0, 1)).toBe(0);
    });
});
