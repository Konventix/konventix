import { describe, expect, it } from 'vitest';
import { groupByCategory } from './shopGroups';

type P = { id: string; category: { id: string; name: string } | null };

const drinks = { id: 'c1', name: 'Drinks' };
const food = { id: 'c2', name: 'Food' };

describe('groupByCategory', () => {
    it('cuts the server-ordered list into one run per heading, uncategorised last', () => {
        const products: P[] = [
            { id: 'a', category: drinks },
            { id: 'b', category: drinks },
            { id: 'c', category: food },
            { id: 'd', category: null },
            { id: 'e', category: null },
        ];

        const groups = groupByCategory(products);

        expect(groups.map((group) => group.category?.name ?? null)).toEqual([
            'Drinks',
            'Food',
            null,
        ]);
        expect(groups.map((group) => group.products.map((p) => p.id))).toEqual([
            ['a', 'b'],
            ['c'],
            ['d', 'e'],
        ]);
    });

    it('answers no groups for no products', () => {
        expect(groupByCategory([])).toEqual([]);
    });

    it('keeps two separate runs of the same heading apart', () => {
        const groups = groupByCategory<P>([
            { id: 'a', category: drinks },
            { id: 'b', category: food },
            { id: 'c', category: drinks },
        ]);

        expect(groups).toHaveLength(3);
    });
});
