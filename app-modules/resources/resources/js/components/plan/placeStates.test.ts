import { describe, expect, it } from 'vitest';
import {
    holderText,
    occupancyStateText,
    seatNotPickedText,
    seatRowText,
    seatRowTitle,
} from './placeStates';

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
        holderUsername: null,
        registrationUrl: null,
        competitionEntries: [],
        seatRow: null,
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

describe("a row ticket's place (ADR-0090, D-RES-14)", () => {
    const seatRow = (overrides = {}) => ({
        id: 'row-1',
        label: 'Reihe 3',
        groupName: 'Clan XY' as string | null,
        claimId: 'claim-1',
        picked: true,
        canEditGroupName: false,
        ...overrides,
    });

    it('reads blocked by a row ticket, not booked', () => {
        expect(
            occupancyStateText('booked', entry({ seatRow: seatRow() })),
        ).toBe('Blocked by row ticket');
        expect(occupancyStateText('booked', entry())).toBe('Booked');
    });

    it('names the row, the ticket and the group; nothing for a place of another kind', () => {
        expect(seatRowText(entry({ seatRow: seatRow() }))).toBe(
            'Reihe 3 · Row ticket · Clan XY',
        );
        expect(
            seatRowText(entry({ seatRow: seatRow({ groupName: null }) })),
        ).toBe('Reihe 3 · Row ticket');
        expect(seatRowText(entry())).toBeNull();
        expect(seatRowText(undefined)).toBeNull();
    });

    it('names the person who picked the seat, and nobody on an unpicked one', () => {
        expect(
            holderText(
                entry({ holderName: 'Anna Beispiel', seatRow: seatRow() }),
            ),
        ).toBe('Anna Beispiel');
        // Not even "Name not available": the seat belongs to the row.
        expect(
            holderText(entry({ seatRow: seatRow({ picked: false }) })),
        ).toBeNull();
        expect(
            seatNotPickedText(entry({ seatRow: seatRow({ picked: false }) })),
        ).toBe('Seat not picked');
        expect(seatNotPickedText(entry({ seatRow: seatRow() }))).toBeNull();
    });

    it('words the hover: row, ticket, group and the occupant — or "seat not picked"', () => {
        expect(
            seatRowTitle(
                'A-1',
                entry({ holderName: 'Anna Beispiel', seatRow: seatRow() }),
            ),
        ).toBe('A-1: Reihe 3 · Row ticket · Clan XY · Anna Beispiel');
        expect(
            seatRowTitle('A-2', entry({ seatRow: seatRow({ picked: false }) })),
        ).toBe('A-2: Reihe 3 · Row ticket · Clan XY · Seat not picked');
        expect(seatRowTitle('A-3', entry())).toBeNull();
    });
});
