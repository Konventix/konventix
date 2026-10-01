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

    it('lets a caller override a side edge, shadow variant or pill radius', () => {
        expect(cn('edge-overlays-l', 'border-l-0')).toBe('border-l-0');
        expect(cn('edge-overlays-t', 'border-0')).toBe('border-0');
        expect(cn('edge-overlays-r edge-overlays-l', 'border-x-0')).toBe(
            'border-x-0',
        );
        expect(cn('edge-overlays-l', 'edge-overlays-r')).toBe(
            'edge-overlays-l edge-overlays-r',
        );
        expect(cn('edge-overlays', 'border-l-0')).toBe(
            'edge-overlays border-l-0',
        );
        expect(cn('shadow-overlays-menu', 'shadow-none')).toBe('shadow-none');
        expect(cn('rounded-controls-pill', 'rounded-md')).toBe('rounded-md');
    });

    it('keeps a group token beside a border colour', () => {
        expect(cn('rounded-controls edge-overlays', 'border-border')).toBe(
            'rounded-controls edge-overlays border-border',
        );
    });

    it('knows the slice-5b steps and flat utilities', () => {
        expect(cn('rounded-surfaces-inset', 'rounded-surfaces-hero')).toBe(
            'rounded-surfaces-hero',
        );
        expect(cn('rounded-controls-lg', 'rounded-none')).toBe('rounded-none');
        expect(cn('shadow-controls-flat', 'shadow-none')).toBe('shadow-none');
        expect(cn('shadow-overlays-menu', 'shadow-overlays-flyout')).toBe(
            'shadow-overlays-flyout',
        );
        expect(cn('edge-controls-flat bg-primary', 'border-0')).toBe(
            'bg-primary border-0',
        );
        expect(cn('edge-surfaces-dashed', 'edge-surfaces')).toBe(
            'edge-surfaces',
        );
        expect(cn('border-controls-flat', 'border-transparent')).toBe(
            'border-transparent',
        );
    });
});
