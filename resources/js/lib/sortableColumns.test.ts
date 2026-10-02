import { describe, expect, it } from 'vitest';
import {
    sortingFromServer,
    sortingToServer,
    unsortableColumns,
} from './sortableColumns';

describe('unsortableColumns', () => {
    it('lists columns marked sortable that the server does not allow', () => {
        const columns = [
            { id: 'name', enableSorting: true },
            { id: 'eventName', enableSorting: true },
            { id: 'price', enableSorting: false },
        ];
        expect(unsortableColumns(columns, ['name'])).toEqual(['eventName']);
    });

    it('says nothing when the server did not echo its sorts', () => {
        expect(
            unsortableColumns([{ id: 'x', enableSorting: true }], undefined),
        ).toEqual([]);
    });

    it('compares the sort key, not the column id', () => {
        const columns = [
            {
                id: 'eventName',
                enableSorting: true,
                meta: { sortKey: 'event' },
            },
        ];
        expect(unsortableColumns(columns, ['event'])).toEqual([]);
        expect(unsortableColumns(columns, ['eventName'])).toEqual(['event']);
    });
});

describe('sorting mapping', () => {
    const columns = [
        { id: 'name' },
        { id: 'eventName', meta: { sortKey: 'event' } },
    ];

    it('maps a column id to the sort key the server knows', () => {
        expect(
            sortingToServer(columns, [{ id: 'eventName', desc: true }]),
        ).toEqual([{ id: 'event', desc: true }]);
        expect(sortingToServer(columns, [{ id: 'name', desc: false }])).toEqual(
            [{ id: 'name', desc: false }],
        );
    });

    it('maps a server sort key back to the column id', () => {
        expect(
            sortingFromServer(columns, [{ id: 'event', desc: false }]),
        ).toEqual([{ id: 'eventName', desc: false }]);
    });

    it('keeps an unknown id as it is', () => {
        expect(sortingToServer(columns, [{ id: 'zzz', desc: false }])).toEqual([
            { id: 'zzz', desc: false },
        ]);
        expect(
            sortingFromServer(columns, [{ id: 'zzz', desc: false }]),
        ).toEqual([{ id: 'zzz', desc: false }]);
    });
});
