import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

import { choiceLabel } from './choiceLabel';

describe('choiceLabel', () => {
    it('is the plain name for an active sponsor', () => {
        expect(choiceLabel({ name: 'Acme', active: true })).toBe('Acme');
    });

    it('marks an inactive sponsor', () => {
        expect(choiceLabel({ name: 'Acme', active: false })).toBe(
            'Acme (Inactive)',
        );
    });
});
