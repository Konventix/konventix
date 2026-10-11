import { describe, expect, it } from 'vitest';
import { brandNameOf, documentTitle } from './documentTitle';

describe('documentTitle', () => {
    it('joins the page title and the brand name', () => {
        expect(documentTitle('Welcome', 'LAN Party')).toBe(
            'Welcome - LAN Party',
        );
    });

    it('uses the brand name alone without a page title', () => {
        expect(documentTitle('', 'LAN Party')).toBe('LAN Party');
    });

    it('escapes the brand name so it cannot end the title element', () => {
        // Derivation: & first, then < and >, so the entity is not doubled.
        expect(documentTitle('Welcome', 'A</title><script>x</script>&')).toBe(
            'Welcome - A&lt;/title&gt;&lt;script&gt;x&lt;/script&gt;&amp;',
        );
    });

    it('leaves the page title as Inertia escaped it', () => {
        expect(documentTitle('Tom &amp; Jerry', 'B')).toBe(
            'Tom &amp; Jerry - B',
        );
    });
});

describe('brandNameOf', () => {
    it('reads the brand from the page it is given', () => {
        expect(brandNameOf({ name: 'Brand A' }, 'Fallback')).toBe('Brand A');
    });

    it('falls back when the page carries no usable name', () => {
        expect(brandNameOf({}, 'Fallback')).toBe('Fallback');
        expect(brandNameOf({ name: '' }, 'Fallback')).toBe('Fallback');
        expect(brandNameOf({ name: 3 }, 'Fallback')).toBe('Fallback');
        expect(brandNameOf(undefined, 'Fallback')).toBe('Fallback');
    });

    it('keeps interleaved titles on their own brand', () => {
        // The title callback receives each app's own page, so computing the
        // two titles in any order cannot leak one brand into the other.
        const pageA = { name: 'Brand A' };
        const pageB = { name: 'Brand B' };
        const titleB = documentTitle('Home', brandNameOf(pageB, 'F'));
        const titleA = documentTitle('Home', brandNameOf(pageA, 'F'));

        expect(titleA).toBe('Home - Brand A');
        expect(titleB).toBe('Home - Brand B');
    });
});
