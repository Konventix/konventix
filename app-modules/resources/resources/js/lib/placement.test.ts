import { describe, expect, it } from 'vitest';
import {
    assignmentsOf,
    buildRows,
    chosenElsewhere,
    filterPlaces,
    groupByZone,
    hasChanges,
    mayBlank,
    prefillPlace,
    releasesOf,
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

describe('buildRows', () => {
    const ticket = (id: string) => ({ id, holderName: null });

    it('adds unbound extra rows for quantity beyond the tickets', () => {
        const rows = buildRows({ quantity: 3, admissions: [ticket('t1')] }, []);

        expect(rows.map((r) => r.kind)).toEqual(['ticket', 'extra', 'extra']);
        expect(rows.map((r) => r.admissionId)).toEqual(['t1', null, null]);
    });

    it('prefills a ticket row from its own booking, else from unbound seats in order', () => {
        const rows = buildRows(
            { quantity: 3, admissions: [ticket('t1'), ticket('t2')] },
            [
                { placeId: 'p1', admissionId: null },
                { placeId: 'p2', admissionId: 't2' },
                { placeId: 'p3', admissionId: null },
            ],
        );

        expect(rows.map((r) => r.placeId)).toEqual(['p1', 'p2', 'p3']);
    });

    it('fills plain seat rows of a claim without tickets from the current places', () => {
        const rows = buildRows({ quantity: 2, admissions: [] }, [
            { placeId: 'p1', admissionId: null },
        ]);

        expect(rows.map((r) => [r.kind, r.placeId])).toEqual([
            ['seat', 'p1'],
            ['seat', ''],
        ]);
    });
});

describe('releasesOf', () => {
    const current = [
        { placeId: 'p1', admissionId: 't1' },
        { placeId: 'p2', admissionId: 't2' },
        { placeId: 'p3', admissionId: null },
    ];
    const row = (
        kind: 'ticket' | 'extra' | 'seat',
        admissionId: string | null,
        placeId: string,
    ) => ({ kind, admissionId, placeId });

    it('returns the cleared seated ticket rows only', () => {
        expect(
            releasesOf(
                [row('ticket', 't1', ''), row('ticket', 't2', 'p2')],
                current,
            ),
        ).toEqual(['t1']);
    });

    it('ignores extra-seat rows and rows that had no place', () => {
        expect(
            releasesOf(
                [
                    row('extra', null, ''),
                    row('seat', null, ''),
                    row('ticket', 't9', ''),
                ],
                current,
            ),
        ).toEqual([]);
    });

    it('does not release a ticket that moved to another place', () => {
        expect(releasesOf([row('ticket', 't1', 'p9')], current)).toEqual([]);
    });
});

describe('mayBlank', () => {
    const current = [{ placeId: 'p1', admissionId: 't1' }];

    it('forbids blanking a seated ticket row without the release capability', () => {
        const row = { kind: 'ticket' as const, admissionId: 't1' };

        expect(mayBlank(row, current, false)).toBe(false);
        expect(mayBlank(row, current, true)).toBe(true);
    });

    it('allows blanking unseated ticket rows and other row kinds', () => {
        expect(
            mayBlank({ kind: 'ticket', admissionId: 't2' }, current, false),
        ).toBe(true);
        expect(
            mayBlank({ kind: 'extra', admissionId: null }, current, false),
        ).toBe(true);
    });
});

describe('hasChanges', () => {
    const current = [
        { placeId: 'p1', admissionId: 't1' },
        { placeId: 'p2', admissionId: 't2' },
    ];

    it('is false when every row holds its place', () => {
        expect(
            hasChanges(
                [
                    { admissionId: 't1', placeId: 'p1' },
                    { admissionId: 't2', placeId: 'p2' },
                ],
                current,
            ),
        ).toBe(false);
    });

    it('is true for a swap, a clear or a new place', () => {
        expect(
            hasChanges(
                [
                    { admissionId: 't1', placeId: 'p2' },
                    { admissionId: 't2', placeId: 'p1' },
                ],
                current,
            ),
        ).toBe(true);
        expect(
            hasChanges(
                [
                    { admissionId: 't1', placeId: 'p1' },
                    { admissionId: 't2', placeId: '' },
                ],
                current,
            ),
        ).toBe(true);
        expect(hasChanges([{ admissionId: null, placeId: 'p3' }], [])).toBe(
            true,
        );
    });

    it('treats an unbound row on a held place as unchanged', () => {
        expect(
            hasChanges(
                [{ admissionId: null, placeId: 'p1' }],
                [{ placeId: 'p1', admissionId: null }],
            ),
        ).toBe(false);
    });
});

describe('prefillPlace (a tap on the plan, F3c)', () => {
    const offered = [{ id: 'p1' }, { id: 'p2' }, { id: 'p3' }];

    it('puts the place on the first row without one', () => {
        expect(
            prefillPlace(
                [{ placeId: 'p1' }, { placeId: '' }, { placeId: '' }],
                'p3',
                offered,
            ),
        ).toEqual({ outcome: 'filled', index: 1 });
        expect(prefillPlace([{ placeId: '' }], 'p2', offered)).toEqual({
            outcome: 'filled',
            index: 0,
        });
    });

    it('leaves a place the claim already holds alone', () => {
        expect(
            prefillPlace([{ placeId: 'p2' }, { placeId: '' }], 'p2', offered),
        ).toEqual({ outcome: 'already-there', index: null });
    });

    it('says so when the claim may not have the place: another category, or taken since', () => {
        expect(prefillPlace([{ placeId: '' }], 'p9', offered)).toEqual({
            outcome: 'not-offered',
            index: null,
        });
        // Not offered is the answer even when no row is free: the place is the reason.
        expect(prefillPlace([{ placeId: 'p1' }], 'p9', offered)).toEqual({
            outcome: 'not-offered',
            index: null,
        });
    });

    it('says so when every row has a place already', () => {
        expect(
            prefillPlace([{ placeId: 'p1' }, { placeId: 'p2' }], 'p3', offered),
        ).toEqual({ outcome: 'no-empty-row', index: null });
    });
});

describe('buildRows in row mode (ADR-0090 §7.4)', () => {
    it('gives each ticket its own row, starts an unpicked one empty and adds no extra seats', () => {
        const rows = buildRows(
            {
                quantity: 4,
                admissions: [
                    { id: 't1', holderName: 'Anna' },
                    { id: 't2', holderName: null },
                ],
            },
            [
                { placeId: 'p1', admissionId: null },
                { placeId: 'p2', admissionId: 't1' },
                { placeId: 'p3', admissionId: null },
                { placeId: 'p4', admissionId: null },
            ],
            true,
        );

        expect(
            rows.map((row) => [row.kind, row.admissionId, row.placeId]),
        ).toEqual([
            ['ticket', 't1', 'p2'],
            ['ticket', 't2', ''],
        ]);
    });
});
