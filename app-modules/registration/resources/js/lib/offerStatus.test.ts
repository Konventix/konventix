import { describe, expect, it } from 'vitest';
import { offerBadge } from './offerStatus';

describe('offerBadge', () => {
    it('says nothing for a type on public sale', () => {
        expect(offerBadge('offered', null)).toBeNull();
    });

    it('names why a type is missing publicly', () => {
        expect(offerBadge('link', null)?.text).toBe('Link only');
        expect(offerBadge('invite', null)?.text).toBe('Invitation only');
        expect(offerBadge('ended', null)?.text).toBe('Sale ended');
        expect(
            offerBadge('not_yet', '2026-11-01T10:00:00+01:00')?.text,
        ).toContain('On sale from');
    });

    it('outlines the not-yet badge and keeps the others secondary', () => {
        expect(
            offerBadge('not_yet', '2026-11-01T10:00:00+01:00')?.variant,
        ).toBe('outline');
        expect(offerBadge('link', null)?.variant).toBe('secondary');
    });

    it('says nothing for an unknown offer value', () => {
        expect(offerBadge('mystery', null)).toBeNull();
    });
});
