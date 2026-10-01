import { describe, expect, it } from 'vitest';
import { documentTitle } from './documentTitle';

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
