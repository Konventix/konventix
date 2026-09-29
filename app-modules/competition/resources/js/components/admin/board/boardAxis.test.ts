import { describe, expect, it } from 'vitest';
import {
    bandGeometry,
    canvasWidth,
    dayBoundaries,
    hashFor,
    parseHash,
    rangeOf,
    timeFor,
    xFor,
} from './boardAxis';

const HOUR = 3_600_000;
const event = rangeOf('2026-11-20T17:00:00Z', '2026-11-22T09:00:00Z'); // 40 hours

describe('board axis', () => {
    it('maps time to x and back', () => {
        expect(xFor(event.start + 10 * HOUR, event, 4000)).toBe(1000);
        expect(timeFor(1000, event, 4000)).toBe(event.start + 10 * HOUR);
        expect(xFor(event.start, { start: 5, end: 5 }, 100)).toBe(0);
    });

    it('widens the canvas so the viewport shows the zoom span', () => {
        expect(canvasWidth(event, 'event', 1200)).toBe(1200);
        expect(canvasWidth(event, 'day', 1200)).toBe(2000);
        expect(canvasWidth(event, 'six-hours', 1200)).toBe(8000);
    });

    it('clips a pause band to the event and drops one outside it', () => {
        expect(
            bandGeometry(
                '2026-11-20T15:00:00Z',
                '2026-11-20T19:00:00Z',
                event,
                4000,
            ),
        ).toEqual({ left: 0, width: 200 });
        expect(
            bandGeometry(
                '2026-11-23T00:00:00Z',
                '2026-11-23T02:00:00Z',
                event,
                4000,
            ),
        ).toBeNull();
    });

    it('labels local midnights, including the 25-hour day of the DST change', () => {
        const october = rangeOf('2026-10-24T08:00:00Z', '2026-10-27T08:00:00Z');
        const days = dayBoundaries(october, 'Europe/Berlin');

        expect(days.map((day) => day.date)).toEqual([
            '2026-10-25',
            '2026-10-26',
            '2026-10-27',
        ]);
        expect(new Date(days[0].at).toISOString()).toBe(
            '2026-10-24T22:00:00.000Z',
        );
        expect(new Date(days[1].at).toISOString()).toBe(
            '2026-10-25T23:00:00.000Z',
        );
        expect(days[1].at - days[0].at).toBe(25 * HOUR);
    });

    it('keeps the zoom and the visible start in the hash', () => {
        expect(hashFor('day', 1_700_000_000_000)).toBe(
            '#zoom=day&at=1700000000000',
        );
        expect(parseHash('#zoom=six-hours&at=42')).toEqual({
            zoom: 'six-hours',
            at: 42,
        });
        expect(parseHash('#nonsense')).toEqual({ zoom: 'event', at: null });
    });
});
