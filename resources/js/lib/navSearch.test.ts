import { describe, expect, it } from 'vitest';
import { filterNavGroups, normalizeSearch } from './navSearch';
import type { SearchableGroup } from './navSearch';

type Item = { label: string; labelSource: string; url: string };

function item(label: string, labelSource: string): Item {
    return { label, labelSource, url: `/${labelSource}` };
}

function groups(): SearchableGroup<Item>[] {
    return [
        {
            label: 'Handel',
            source: 'Commerce',
            items: [
                item('Bestellungen', 'Orders'),
                item('Übersicht', 'Overview'),
            ],
        },
        {
            label: 'Identität',
            source: 'Identity',
            items: [item('Benutzer', 'Users'), item('Rollen', 'Roles')],
        },
    ];
}

function labels(
    result: ReturnType<typeof filterNavGroups<SearchableGroup<Item>>>,
): string[] {
    return result.flatMap((group) =>
        group.items.map((entry) => entry.item.label),
    );
}

describe('normalizeSearch', () => {
    it('lower-cases, strips accents, maps ß and trims', () => {
        expect(normalizeSearch('  ÜBERsicht ')).toBe('ubersicht');
        expect(normalizeSearch('Identität')).toBe('identitat');
        expect(normalizeSearch('Straße')).toBe('strasse');
    });
});

describe('filterNavGroups', () => {
    it('returns everything unchanged for an empty query', () => {
        const input = groups();
        const result = filterNavGroups(input, '   ');

        expect(labels(result)).toEqual([
            'Bestellungen',
            'Übersicht',
            'Benutzer',
            'Rollen',
        ]);
        expect(
            result.every((g) => g.items.every((e) => e.englishHint === null)),
        ).toBe(true);
    });

    it('finds an item by its English source term and flags it', () => {
        const result = filterNavGroups(groups(), 'orders');

        expect(labels(result)).toEqual(['Bestellungen']);
        expect(result[0].items[0].englishHint).toBe('Orders');
    });

    it('still finds an item by a locale prefix, without a hint', () => {
        const result = filterNavGroups(groups(), 'Bestell');

        expect(labels(result)).toEqual(['Bestellungen']);
        expect(result[0].items[0].englishHint).toBeNull();
    });

    it('ignores accents', () => {
        expect(labels(filterNavGroups(groups(), 'uber'))).toEqual([
            'Übersicht',
        ]);
    });

    it('lists every item of a group matched by its English or locale name', () => {
        expect(labels(filterNavGroups(groups(), 'identity'))).toEqual([
            'Benutzer',
            'Rollen',
        ]);
        expect(labels(filterNavGroups(groups(), 'identität'))).toEqual([
            'Benutzer',
            'Rollen',
        ]);
        expect(labels(filterNavGroups(groups(), 'identitat'))).toEqual([
            'Benutzer',
            'Rollen',
        ]);
    });

    it('sorts locale matches before English-only matches inside a group', () => {
        const input: SearchableGroup<Item>[] = [
            {
                label: 'Handel',
                source: 'Commerce',
                items: [
                    item('Zahlungen', 'Payment orders'),
                    item('Ordner', 'Folders'),
                ],
            },
        ];
        const result = filterNavGroups(input, 'ord');

        expect(labels(result)).toEqual(['Ordner', 'Zahlungen']);
        expect(result[0].items.map((e) => e.englishHint)).toEqual([
            null,
            'Payment orders',
        ]);
    });

    it('drops groups with no match and shows no hint when label equals source', () => {
        const input: SearchableGroup<Item>[] = [
            { label: 'A', source: 'A', items: [item('Events', 'Events')] },
        ];

        expect(filterNavGroups(input, 'zzz')).toEqual([]);
        expect(
            filterNavGroups(input, 'events')[0].items[0].englishHint,
        ).toBeNull();
    });
});
