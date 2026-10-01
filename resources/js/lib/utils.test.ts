import { describe, expect, it } from 'vitest';
import { cn } from './utils';

/**
 * A caller that overrides a primitive's shape still wins (plan "Resolved"
 * 12): tailwind-merge has to know the group tokens to drop them.
 */
describe('cn', () => {
    it('lets a caller replace a group radius, shadow or border width', () => {
        expect(cn('rounded-controls', 'rounded-full')).toBe('rounded-full');
        expect(cn('h-9 shadow-controls', 'shadow-none')).toBe(
            'h-9 shadow-none',
        );
        expect(cn('edge-controls border-input', 'border-0')).toBe(
            'border-input border-0',
        );
        expect(cn('sm:rounded-overlays', 'sm:rounded-none')).toBe(
            'sm:rounded-none',
        );
    });

    it('keeps a group token beside a border colour', () => {
        expect(cn('rounded-controls edge-overlays', 'border-border')).toBe(
            'rounded-controls edge-overlays border-border',
        );
    });
});
