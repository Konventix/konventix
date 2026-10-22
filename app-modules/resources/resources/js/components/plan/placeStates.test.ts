import { describe, expect, it } from 'vitest';
import { holderText, occupancyStateText } from './placeStates';

/**
 * D-RES-04: what the organiser's plan says about a place, in words — the map
 * draws "taken" for booked and held alike, so the words carry the difference.
 */
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

function entry(overrides: Partial<OccupancyPlace> = {}): OccupancyPlace {
    return {
        state: 'booked',
        holderType: 'registration',
        registrationId: 'r1',
        bookingId: 'b1',
        holderName: null,
        registrationUrl: null,
        competitionEntries: [],
        ...overrides,
    };
}

describe('occupancyStateText', () => {
    it.each([
        ['free', 'Free'],
        ['booked', 'Booked'],
        ['held', 'Held'],
        ['unavailable', 'Not available'],
        ['mine', 'Yours'],
        [undefined, 'Free'],
    ] as const)('says %s as %s', (state, text) => {
        expect(occupancyStateText(state)).toBe(text);
    });
});

describe('holderText', () => {
    it('names the holder the server named', () => {
        expect(holderText(entry({ holderName: 'Berta Beispiel' }))).toBe(
            'Berta Beispiel',
        );
    });

    it('says an organisation reservation names nobody, and an unnamed registration is not named', () => {
        expect(holderText(entry({ holderType: 'operator' }))).toBe(
            'Reserved by the organisers',
        );
        expect(holderText(entry())).toBe('Name not available');
    });

    it('has nothing to say about a place nobody has', () => {
        expect(holderText(undefined)).toBeNull();
        expect(
            holderText(
                entry({
                    state: 'free',
                    holderType: null,
                    registrationId: null,
                    bookingId: null,
                }),
            ),
        ).toBeNull();
        // A blocked place has a state but no holder.
        expect(
            holderText(entry({ state: 'unavailable', bookingId: null })),
        ).toBeNull();
    });
});
