import { describe, expect, it } from 'vitest';
import { joinWallClock, wallClockParts } from './wallClock';

describe('wall clock (ADR-0027)', () => {
    it('splits and joins without touching the zone', () => {
        expect(wallClockParts('2026-11-20 18:00:00')).toEqual([
            '2026-11-20',
            '18:00',
            '00',
        ]);
        expect(joinWallClock('', '2026-11-20', '18:00')).toBe(
            '2026-11-20 18:00:00',
        );
    });

    it('keeps the stored seconds when only the time changes', () => {
        expect(
            joinWallClock('2026-11-20 18:00:30', '2026-11-20', '19:00'),
        ).toBe('2026-11-20 19:00:30');
    });

    it('defaults a missing time to midnight and an empty date to empty', () => {
        expect(joinWallClock('', '2026-11-20', '')).toBe('2026-11-20 00:00:00');
        expect(joinWallClock('', '', '18:00')).toBe('');
    });
});
