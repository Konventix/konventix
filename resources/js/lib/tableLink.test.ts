import { describe, expect, it } from 'vitest';
import { hrefUrl, tableLinkKind } from './tableLink';

describe('tableLinkKind', () => {
    it('renders text when there is no target', () => {
        expect(tableLinkKind(null)).toBe('text');
        expect(tableLinkKind(undefined)).toBe('text');
        expect(tableLinkKind('')).toBe('text');
    });

    it('renders an Inertia link for an internal target', () => {
        expect(tableLinkKind('/admin/events/1')).toBe('inertia');
        expect(tableLinkKind({ url: '/admin/events/1' })).toBe('inertia');
    });

    it('renders an anchor for an external target', () => {
        expect(tableLinkKind('https://sxlan.de/sx31', true)).toBe('anchor');
    });
});

describe('hrefUrl', () => {
    it('reads Wayfinder route objects and strings alike', () => {
        expect(hrefUrl({ url: '/a' })).toBe('/a');
        expect(hrefUrl('/b')).toBe('/b');
    });
});
