import { describe, expect, it } from 'vitest';
import {
    countEntries,
    filterCategories,
    slugFromHash,
    stripTags,
} from './accordion';

const category = (
    slug: string,
    entries: { slug: string; question: string; answerHtml: string }[],
) => ({
    id: slug,
    slug,
    title: slug,
    description: null,
    entries: entries.map((e, i) => ({
        id: `${slug}-${i}`,
        visibility: 'public',
        ...e,
    })),
});

describe('slugFromHash', () => {
    it('reads the anchor, decoded, and nothing for an empty or broken hash', () => {
        expect(slugFromHash('#parkplaetze')).toBe('parkplaetze');
        expect(slugFromHash('#k%C3%A4se')).toBe('käse');
        expect(slugFromHash('')).toBeNull();
        expect(slugFromHash('#')).toBeNull();
        expect(slugFromHash('#%E0%A4%A')).toBeNull();
    });
});

describe('filterCategories', () => {
    const data = [
        category('tickets', [
            {
                slug: 'a',
                question: 'Parkplätze?',
                answerHtml: '<p>Ja, <strong>100</strong></p>',
            },
        ]),
        category('essen', [
            { slug: 'b', question: 'Pizza?', answerHtml: '<p>Parkbank</p>' },
        ]),
    ];

    it('matches question and answer text, not markup, case-insensitively, and drops empty categories', () => {
        expect(filterCategories(data, 'PARK').map((c) => c.slug)).toEqual([
            'tickets',
            'essen',
        ]);
        expect(filterCategories(data, 'strong')).toEqual([]);
        expect(filterCategories(data, 'pizza').map((c) => c.slug)).toEqual([
            'essen',
        ]);
        expect(countEntries(filterCategories(data, ''))).toBe(2);
    });
    it('strips tags to a single-spaced text', () => {
        expect(stripTags('<p>a</p><p>b  c</p>')).toBe('a b c');
    });
});
