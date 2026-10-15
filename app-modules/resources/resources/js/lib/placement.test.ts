import { describe, expect, it } from 'vitest';
import {
    assignmentsOf,
    chosenElsewhere,
    filterPlaces,
    groupByZone,
} from './placement';
import type { PlaceOption } from './placement';

const place = (id: string, ref: string, zone: string | null): PlaceOption => ({
    id,
    ref,
    label: ref,
    zone,
    category: 'Standard',
});

describe('chosenElsewhere', () => {
    it('lists the other rows choices and ignores empty rows and the own row', () => {
        expect([...chosenElsewhere(['a', '', 'c'], 0)]).toEqual(['c']);
        expect([...chosenElsewhere(['a', 'b', 'c'], 1)].sort()).toEqual([
            'a',
            'c',
        ]);
    });
});

describe('filterPlaces', () => {
    const places = [place('1', 'A-01', 'Hall'), place('2', 'B-02', 'Annex')];

    it('matches ref, label and zone case-insensitively', () => {
        expect(filterPlaces(places, 'b-0').map((p) => p.id)).toEqual(['2']);
        expect(filterPlaces(places, 'HALL').map((p) => p.id)).toEqual(['1']);
        expect(filterPlaces(places, '  ')).toHaveLength(2);
    });
});

describe('groupByZone', () => {
    it('groups by zone, zoneless last', () => {
        const groups = groupByZone([
            place('1', 'X-1', null),
            place('2', 'B-1', 'Hall'),
            place('3', 'A-1', 'Annex'),
            place('4', 'B-2', 'Hall'),
        ]);

        expect(groups.map((g) => g.zone)).toEqual(['Annex', 'Hall', null]);
        expect(groups[1].places.map((p) => p.id)).toEqual(['2', '4']);
    });
});

describe('assignmentsOf', () => {
    it('drops rows without a place', () => {
        expect(
            assignmentsOf([
                { admissionId: 'x', placeId: 'p' },
                { admissionId: 'y', placeId: '' },
            ]),
        ).toEqual([{ admissionId: 'x', placeId: 'p' }]);
    });
});
