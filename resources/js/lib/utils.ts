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
 * The slice-5b steps and flat utilities (plan "Resolved" 22, 23) merge the same way; `border-controls-flat` is a border colour.
 */
const twMerge = extendTailwindMerge<
    | 'theme-edge'
    | 'theme-edge-t'
    | 'theme-edge-r'
    | 'theme-edge-b'
    | 'theme-edge-l'
>({
    extend: {
        theme: {
            radius: [
                'controls',
                'controls-inner',
                'controls-pill',
                'controls-xs',
                'controls-sm',
                'controls-lg',
                'surfaces',
                'surfaces-panel',
                'surfaces-inset',
                'surfaces-hero',
                'overlays',
                'overlays-menu',
                'overlays-item',
                'overlays-xs',
                'overlays-arrow',
            ],
            shadow: [
                'controls',
                'controls-flat',
                'surfaces',
                'surfaces-flat',
                'overlays',
                'overlays-menu',
                'overlays-flyout',
            ],
        },
        classGroups: {
            'theme-edge': [
                'edge-controls',
                'edge-controls-flat',
                'edge-surfaces',
                'edge-surfaces-dashed',
                'edge-overlays',
            ],
            'border-color': ['border-controls-flat'],
            'theme-edge-t': ['edge-overlays-t'],
            'theme-edge-r': ['edge-overlays-r'],
            'theme-edge-b': ['edge-overlays-b'],
            'theme-edge-l': ['edge-overlays-l'],
        },
        conflictingClassGroups: {
            'theme-edge': [
                'border-w',
                'theme-edge-t',
                'theme-edge-r',
                'theme-edge-b',
                'theme-edge-l',
            ],
            'border-w': [
                'theme-edge',
                'theme-edge-t',
                'theme-edge-r',
                'theme-edge-b',
                'theme-edge-l',
            ],
            'border-w-x': ['theme-edge-r', 'theme-edge-l'],
            'border-w-y': ['theme-edge-t', 'theme-edge-b'],
            'border-w-t': ['theme-edge-t'],
            'border-w-r': ['theme-edge-r'],
            'border-w-b': ['theme-edge-b'],
            'border-w-l': ['theme-edge-l'],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(href: NonNullable<InertiaLinkProps['href']>) {
    return typeof href === 'string' ? href : href?.url;
}
