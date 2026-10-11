import { describe, expect, it } from 'vitest';
import { blankRow, moveRow, payloadOf, rowsOf } from './prizeRows';

describe('prize form rows', () => {
    const rows = rowsOf([
        {
            id: 'a',
            placement: '1. Platz',
            prize: 'Gutschein',
            description: null,
            imageMediaId: null,
            sponsorId: 's1',
        },
        {
            id: 'b',
            placement: '2. Platz',
            prize: 'Mauspad',
            description: 'Für alle.',
            imageMediaId: 'm1',
            sponsorId: null,
        },
    ]);

    it('keeps the stored rows with their ids as keys', () => {
        expect(rows.map((row) => row.key)).toEqual(['a', 'b']);
        expect(rows[0].description).toBe('');
    });

    it('moves a row up or down and leaves the ends alone', () => {
        expect(moveRow(rows, 1, -1).map((row) => row.key)).toEqual(['b', 'a']);
        expect(moveRow(rows, 0, 1).map((row) => row.key)).toEqual(['b', 'a']);
        expect(moveRow(rows, 0, -1).map((row) => row.key)).toEqual(['a', 'b']);
        expect(moveRow(rows, 1, 1).map((row) => row.key)).toEqual(['a', 'b']);
    });

    it('gives each new row its own key', () => {
        expect(blankRow().key).not.toBe(blankRow().key);
    });

    it('sends trimmed rows without keys, a blank description as null', () => {
        expect(
            payloadOf([{ ...rows[1], description: '  ', placement: ' 2. ' }]),
        ).toEqual([
            {
                placement: '2.',
                prize: 'Mauspad',
                description: null,
                imageMediaId: 'm1',
                sponsorId: null,
            },
        ]);
    });
});
