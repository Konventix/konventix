import { describe, expect, it } from 'vitest';

/**
 * GitLab #453: every dropdown is `ui/native-select`, whose width classes keep
 * a long option from widening its card on a phone. A raw `<select` in a page
 * brings back the hand-styled, unbounded variants, so none may exist outside
 * the component itself.
 */
const sources = import.meta.glob<string>(
    ['/resources/js/**/*.vue', '/app-modules/*/resources/js/**/*.vue'],
    { query: '?raw', import: 'default', eager: true },
);

describe('native selects', () => {
    it('only NativeSelect.vue renders a <select', () => {
        expect(Object.keys(sources).length).toBeGreaterThan(100);

        const offenders = Object.entries(sources)
            .filter(
                ([file]) =>
                    !file.endsWith('/ui/native-select/NativeSelect.vue'),
            )
            .filter(([, source]) => /<select[\s>]/.test(source))
            .map(([file]) => file);

        expect(
            offenders,
            'use <NativeSelect> from @/components/ui/native-select',
        ).toEqual([]);
    });
});
