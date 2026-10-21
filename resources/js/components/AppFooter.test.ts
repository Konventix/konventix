// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

let footer: Record<string, unknown> = {};

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { footer } }),
    Link: { template: '<a><slot /></a>' },
}));

// The real registry imports every module dialog; resolving none keeps a lazy
// import from finishing after the environment is torn down.
vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: () => null,
}));

import AppFooter from './AppFooter.vue';

const mountFooter = () =>
    mount(AppFooter, {
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => values?.[name] ?? ''),
            },
        },
    });

describe('AppFooter support address', () => {
    beforeEach(() => {
        footer = { links: [], columns: [], version: null };
    });

    it('links the support address with mailto', () => {
        footer = { ...footer, supportEmail: 'support@sx.test' };

        const link = mountFooter().get('a[href="mailto:support@sx.test"]');

        expect(link.text()).toContain('support@sx.test');
    });

    it('draws no mailto link without an address', () => {
        footer = { ...footer, supportEmail: null };

        expect(mountFooter().find('a[href^="mailto:"]').exists()).toBe(false);
    });
});

describe('AppFooter version line', () => {
    beforeEach(() => {
        footer = { links: [], columns: [], version: null };
    });

    it('prints the version it is handed — the server shares Major.Minor only (D-PLT-16)', () => {
        footer = { ...footer, version: '0.34' };

        expect(mountFooter().text()).toContain('Version 0.34');
    });

    it('draws no version line without one', () => {
        expect(mountFooter().text()).not.toContain('Version');
    });
});
