import type { InertiaLinkProps } from '@inertiajs/vue3';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

/**
 * tailwind-merge has to know the element group tokens (ADR-0074): without
 * them `cn('rounded-controls', 'rounded-full')` keeps both classes and the
 * stylesheet's order, not the caller, decides. With them a caller's
 * `rounded-full`, `shadow-none` or `border-0` replaces the group token the
 * way it replaced `rounded-md`, `shadow-xs` or `border` before. An `edge-*`
 * utility sets width and style together and gives way to a width utility.
 */
const twMerge = extendTailwindMerge<'theme-edge'>({
    extend: {
        theme: {
            radius: [
                'controls',
                'controls-inner',
                'controls-pill',
                'surfaces',
                'surfaces-panel',
                'overlays',
                'overlays-menu',
                'overlays-item',
                'overlays-xs',
                'overlays-arrow',
            ],
            shadow: ['controls', 'surfaces', 'overlays', 'overlays-menu'],
        },
        classGroups: {
            'theme-edge': ['edge-controls', 'edge-surfaces', 'edge-overlays'],
        },
        conflictingClassGroups: {
            'theme-edge': ['border-w'],
            'border-w': ['theme-edge'],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(href: NonNullable<InertiaLinkProps['href']>) {
    return typeof href === 'string' ? href : href?.url;
}
