import { describe, expect, it } from 'vitest';
import { stationLine, stationTypeLabel } from './station';

/**
 * The header's station line (D-ADM-09, #620). The catalog is not installed
 * here, so `t()` answers in the English source.
 */
describe('stationLine', () => {
    it('names the station and its type', () => {
        expect(stationLine({ name: 'Einlass Nord', type: 'checkin' })).toBe(
            'Station: Einlass Nord (Check-in)',
        );
        expect(stationLine({ name: 'Infopoint', type: 'pickup' })).toBe(
            'Station: Infopoint (Pickup point)',
        );
    });

    it('shows nothing for a checkpoint without a station', () => {
        expect(stationLine(null)).toBeNull();
        expect(stationLine(undefined)).toBeNull();
        expect(stationLine({ name: '   ', type: 'checkin' })).toBeNull();
    });

    it('names only the station when the type is one this client does not know', () => {
        expect(stationLine({ name: 'Foyer', type: 'cloakroom' })).toBe(
            'Station: Foyer',
        );
    });
});

describe('stationTypeLabel', () => {
    it('words every type the plan editor offers', () => {
        expect(
            [
                'checkin',
                'infopoint',
                'tournament_desk',
                'coffee_bar',
                'pickup',
            ].map(stationTypeLabel),
        ).toEqual([
            'Check-in',
            'Infopoint',
            'Tournament desk',
            'Coffee bar',
            'Pickup point',
        ]);
    });
});
