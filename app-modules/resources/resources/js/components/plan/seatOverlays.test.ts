import { describe, expect, it } from 'vitest';
import {
    entriesDescription,
    fitHandle,
    fitLabel,
    isSeatOverlay,
    SEAT_LABEL_CHARS,
    seatLabelMetrics,
    seatOverlayStatus,
    seatOverlayText,
    seatTeam,
    statusMarker,
} from './seatOverlays';

/**
 * F3d (D-RES-05): what a seat says under each overlay, from the occupancy the
 * server built for a `view-resources` viewer, and how a label fits the seat
 * — horizontally, whatever the turn (D-RES-02). The catalog is not loaded in
 * these tests, so `trans()` hands the English key back.
 */
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;
type Entry = Konventix.Resources.Data.SeatCompetitionEntryData;

function entry(overrides: Partial<Entry> = {}): Entry {
    return {
        competitionId: 'c1',
        competitionName: 'CS2 Cup',
        teamName: 'Fragzone',
        status: 'checked_in',
        ...overrides,
    };
}

function place(overrides: Partial<OccupancyPlace> = {}): OccupancyPlace {
    return {
        state: 'booked',
        holderType: 'registration',
        registrationId: 'r1',
        bookingId: 'b1',
        holderName: 'Berta Beispiel',
        holderUsername: null,
        registrationUrl: null,
        competitionEntries: [],
        seatRow: null,
        ...overrides,
    };
}

describe('seatOverlayText', () => {
    it('says nothing with the overlay off or on a free seat', () => {
        expect(seatOverlayText('none', place())).toBeNull();
        expect(
            seatOverlayText(
                'name',
                place({ bookingId: null, state: 'free', holderName: null }),
            ),
        ).toBeNull();
        expect(seatOverlayText('team', undefined)).toBeNull();
    });

    it('names the occupant, an orga reservation, and nobody the console may not name', () => {
        expect(seatOverlayText('name', place())).toBe('Berta Beispiel');
        expect(
            seatOverlayText(
                'name',
                place({ holderType: 'operator', holderName: null }),
            ),
        ).toBe('Reserved');
        expect(seatOverlayText('name', place({ holderName: null }))).toBeNull();
    });

    it('shows the team of the most current entry the person still plays for', () => {
        const entries = [
            entry({ teamName: 'Gone', status: 'withdrawn' }),
            entry({ teamName: 'Fragzone', status: 'entered' }),
        ];

        expect(seatTeam(entries)?.teamName).toBe('Fragzone');
        expect(
            seatOverlayText('team', place({ competitionEntries: entries })),
        ).toBe('Fragzone');
        expect(
            seatOverlayText(
                'team',
                place({
                    competitionEntries: [entry({ status: 'disqualified' })],
                }),
            ),
        ).toBeNull();
        // Not entered anywhere: no label rather than a word on every seat.
        expect(seatOverlayText('team', place())).toBeNull();
    });

    it('shows the status of the first entry, whatever became of it', () => {
        const withdrawn = place({
            competitionEntries: [entry({ status: 'withdrawn' })],
        });

        expect(seatOverlayText('status', withdrawn)).toBe('Withdrawn');
        expect(seatOverlayStatus('status', withdrawn)).toBe('withdrawn');
        expect(seatOverlayStatus('team', withdrawn)).toBeNull();
        expect(
            seatOverlayText(
                'status',
                place({ competitionEntries: [entry({ status: 'playing' })] }),
            ),
        ).toBe('Playing');
        expect(seatOverlayText('status', place())).toBeNull();
    });
});

describe('the words for the list and the details', () => {
    it('names team, competition and status of every entry', () => {
        expect(
            entriesDescription([
                entry(),
                entry({
                    competitionName: null,
                    teamName: null,
                    status: 'cancelled',
                }),
            ]),
        ).toBe('Fragzone, CS2 Cup: Checked in; Unnamed team: Called off');
        expect(entriesDescription([])).toBeNull();
    });

    it('tells an entry in play from one that is over by shape, not only colour', () => {
        expect(statusMarker('playing').filled).toBe(true);
        expect(statusMarker('incomplete').filled).toBe(true);
        expect(statusMarker('finished').filled).toBe(false);
        expect(statusMarker('disqualified')).toEqual({
            filled: false,
            color: 'var(--danger)',
        });
        expect(statusMarker('checked_in').color).toMatch(/^var\(--/);
    });

    it('accepts only the four overlays', () => {
        expect(['none', 'name', 'team', 'status'].every(isSeatOverlay)).toBe(
            true,
        );
        expect(isSeatOverlay('nick')).toBe(false);
        expect(isSeatOverlay(undefined)).toBe(false);
    });
});

describe('fitting a label onto a seat', () => {
    it('keeps a label that fits, cuts a long one with an ellipsis, and falls back to initials', () => {
        expect(fitLabel('Berta', 8)).toBe('Berta');
        expect(fitLabel('Berta Beispiel', 8)).toBe('Berta B…');
        // No space left hanging before the ellipsis.
        expect(fitLabel('Berta Beispiel', 7)).toBe('Berta…');
        expect(fitLabel('Berta Beispiel', 3)).toBe('BB');
        expect(fitLabel('Ünal Özdemir', 2)).toBe('ÜÖ');
    });

    it('sizes the text from the seat as drawn: a quarter turn swaps width and height', () => {
        const wide = { minX: 0, minY: 0, maxX: 1600, maxY: 800 };
        const upright = seatLabelMetrics(wide, 0);
        const turned = seatLabelMetrics(wide, 1);

        // 42 % of the seat's height on screen, and room for seven at least.
        expect(upright.fontMm).toBeCloseTo(336);
        expect(upright.maxChars).toBeGreaterThanOrEqual(SEAT_LABEL_CHARS);
        // Turned, the seat is 800 wide and 1600 high on screen: the width rules.
        expect(turned.fontMm).toBeLessThan(upright.fontMm);
        expect(turned.maxChars).toBe(SEAT_LABEL_CHARS);
        expect(seatLabelMetrics(wide, 2)).toEqual(upright);
    });

    it('leaves room for the status marker by writing smaller, never shorter', () => {
        const seat = { minX: 0, minY: 0, maxX: 800, maxY: 800 };
        const plain = seatLabelMetrics(seat, 0);
        const marked = seatLabelMetrics(seat, 0, 200);

        expect(marked.fontMm).toBeLessThan(plain.fontMm);
        expect(marked.maxChars).toBe(SEAT_LABEL_CHARS);
    });
});

describe('fitHandle (ADR-0089)', () => {
    it('keeps a handle that fits, cuts one that does not, and never falls back to initials', () => {
        expect(fitHandle('@berta', 7)).toBe('@berta');
        expect(fitHandle('@berta_the_great', 7)).toBe('@berta…');
        expect(fitHandle('@berta_the_great', 4)).toBe('@be…');
        // "@b" would name nobody in particular: a seat that small has no label.
        expect(fitHandle('@berta', 3)).toBeNull();
        expect(fitHandle('@berta', 0)).toBeNull();
    });
});
