import { describe, expect, it } from 'vitest';
import {
    actionsBase,
    assertColumns,
    columnBase,
    customBase,
    sortKeyOf,
} from './columnMeta';

describe('columnBase', () => {
    it('marks the primary column', () => {
        const def = columnBase('primary', 'name', { label: 'Name' });
        expect(def.meta).toMatchObject({
            kind: 'primary',
            align: 'left',
            priority: 'high',
        });
        expect(def.enableSorting).toBe(false);
        expect(def.id).toBe('name');
    });

    it('right-aligns numbers and honours sortable', () => {
        const def = columnBase(
            'number',
            'count',
            { label: 'Count', sortable: true },
            'right',
        );
        expect(def.meta).toMatchObject({ kind: 'number', align: 'right' });
        expect(def.enableSorting).toBe(true);
    });

    it('carries low priority for small screens', () => {
        expect(
            columnBase('text', 'name', { label: 'N', priority: 'low' }).meta
                ?.priority,
        ).toBe('low');
    });

    it('keeps the id as the accessor key and records a sort key when given', () => {
        const def = columnBase('text', 'startsAt', {
            label: 'Start',
            sortable: true,
            sortKey: 'starts_at',
        });
        expect(def.id).toBe('startsAt');
        expect(def.meta?.sortKey).toBe('starts_at');
        expect(
            columnBase('text', 'name', { label: 'N' }).meta?.sortKey,
        ).toBeUndefined();
    });
});

describe('actionsBase / customBase', () => {
    it('names the actions column for screen readers only', () => {
        const def = actionsBase();
        expect(def.id).toBe('actions');
        expect(def.meta).toMatchObject({ kind: 'actions', align: 'right' });
        expect(def.enableSorting).toBe(false);
    });

    it('builds a custom column with its own id, alignment and sort key', () => {
        const def = customBase('seats', {
            label: 'Seats',
            sortable: true,
            align: 'right',
            sortKey: 'seat_count',
        });
        expect(def.id).toBe('seats');
        expect(def.meta).toMatchObject({
            kind: 'custom',
            align: 'right',
            sortKey: 'seat_count',
        });
        expect(def.enableSorting).toBe(true);
    });
});

describe('sortKeyOf', () => {
    it('prefers the meta sort key and falls back to the id', () => {
        expect(
            sortKeyOf(
                columnBase('text', 'startsAt', {
                    label: 'S',
                    sortKey: 'starts_at',
                }),
            ),
        ).toBe('starts_at');
        expect(sortKeyOf(columnBase('text', 'name', { label: 'N' }))).toBe(
            'name',
        );
        expect(sortKeyOf(actionsBase())).toBe('actions');
    });
});

describe('assertColumns', () => {
    const primary = columnBase('primary', 'name', { label: 'Name' });
    const text = columnBase('text', 'other', { label: 'Other' });

    it('accepts one primary column in first place', () => {
        expect(() => assertColumns([primary, text])).not.toThrow();
    });

    it('refuses a primary column that is not first', () => {
        expect(() => assertColumns([text, primary])).toThrow(/first/);
    });

    it('refuses two primary columns', () => {
        expect(() => assertColumns([primary, primary])).toThrow(/once/);
    });

    it('refuses actions anywhere but last', () => {
        expect(() => assertColumns([primary, actionsBase(), text])).toThrow(
            /last/,
        );
    });

    it('accepts actions last', () => {
        expect(() =>
            assertColumns([primary, text, actionsBase()]),
        ).not.toThrow();
    });

    describe('with a selection column', () => {
        const select = columnBase('select', 'select', { label: '' });

        it('accepts one select directly before the primary', () => {
            expect(() => assertColumns([select, primary, text])).not.toThrow();
        });

        it('refuses a select that is not first', () => {
            expect(() => assertColumns([text, select, primary])).toThrow(
                /col.select must be the first/,
            );
        });

        it('refuses two selects', () => {
            expect(() => assertColumns([select, select, primary])).toThrow(
                /once/,
            );
        });

        it('refuses a primary that does not follow the select', () => {
            expect(() => assertColumns([select, text, primary])).toThrow(
                /directly follow/,
            );
        });
    });
});
