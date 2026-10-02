import { describe, expect, it } from 'vitest';
import { fromCalendarValue, toCalendarValue } from './calendarDate';

describe('calendar date bridge (ADR-0027: no zone, no conversion)', () => {
    it('round-trips a wall-clock date', () => {
        expect(fromCalendarValue(toCalendarValue('2026-12-20'))).toBe(
            '2026-12-20',
        );
    });
    it('treats an empty or broken value as no date', () => {
        expect(toCalendarValue('')).toBeUndefined();
        expect(toCalendarValue('2026/20/12')).toBeUndefined();
        expect(toCalendarValue('2026-13-45')).toBeUndefined();
        expect(fromCalendarValue(undefined)).toBe('');
    });
});
