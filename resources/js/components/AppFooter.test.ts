// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

let footer: Record<string, unknown> = {};

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { footer } }),
    Link: { template: '<a><slot /></a>' },
}));

// The real registry imports every module dialog; resolving none keeps a lazy
// import from finishing after the environment is torn down. The one block the
// version test needs is handed over by name, the way the registry would.
const registered = vi.hoisted(() => ({
    components: {} as Record<string, unknown>,
}));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: (name: string) =>
        registered.components[name] ?? null,
}));

import AppFooter from './AppFooter.vue';

/** What the registry would hand over for `platform/blocks/InstanceVersionBlock`. */
const InstanceVersionStub = defineComponent({
    props: {
        prefix: { type: String, default: '' },
        version: { type: String, default: '' },
    },
    template: '<p>{{ prefix }} {{ version }}</p>',
});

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
        footer = { links: [], columns: [] };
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

describe('AppFooter version line (D-PLT-18)', () => {
    beforeEach(() => {
        footer = { links: [], columns: [] };
        registered.components = {};
    });

    it('prints no version of its own, even when a stale page still hands it one', () => {
        footer = { ...footer, version: '0.34.2' };

        const text = mountFooter().text();

        expect(text).not.toContain('Version');
        expect(text).not.toContain('0.34');
    });

    it('shows the version through the instance-version block in a column', () => {
        registered.components['platform/blocks/InstanceVersionBlock'] =
            InstanceVersionStub;
        footer = {
            ...footer,
            columns: [
                {
                    heading: null,
                    blocks: [
                        {
                            key: 'instance-version',
                            component: 'platform/blocks/InstanceVersionBlock',
                            props: { prefix: 'Version', version: '0.34' },
                        },
                    ],
                },
            ],
        };

        expect(mountFooter().text()).toContain('Version 0.34');
    });

    it('draws nothing for the block where no component ships under its name', () => {
        footer = {
            ...footer,
            columns: [
                {
                    heading: null,
                    blocks: [
                        {
                            key: 'instance-version',
                            component: 'platform/blocks/InstanceVersionBlock',
                            props: { prefix: 'Version', version: '0.34' },
                        },
                    ],
                },
            ],
        };

        expect(mountFooter().text()).not.toContain('0.34');
    });
});
