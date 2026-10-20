// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Dashboard from './Dashboard.vue';

/**
 * The console dashboard's operator zone (#556): the system links
 * (`admin.dashboard` slot, DiagnosticsCard) are an operator user's even when
 * no operator card is offered to them, and a brand user gets no Operator
 * section.
 */
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Deferred: { template: '<div><slot /></div>' },
    router: { get: vi.fn() },
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: () =>
        defineComponent({ render: () => h('p', 'system links') }),
}));

const stubs = {
    AdminPageHeader: { template: '<header><slot /></header>' },
    PeriodPicker: true,
    DashboardZone: true,
    AttentionList: true,
};

function mountDashboard(overrides: Record<string, unknown>) {
    return mount(Dashboard, {
        props: {
            operator: { name: 'Konventix' },
            brandName: null,
            operatorUser: true,
            slots: [
                {
                    module: 'platform',
                    component: 'platform/DiagnosticsCard',
                    props: {},
                },
            ],
            period: { key: '30d', from: '', to: '', label: '' },
            cards: [],
            attentionOffered: false,
            ...overrides,
        } as never,
        global: { stubs, mocks: { $t: (key: string) => key } },
    });
}

describe('admin Dashboard operator zone', () => {
    it('shows the system links to an operator user with no operator card', () => {
        const wrapper = mountDashboard({ cards: [] });

        expect(wrapper.text()).toContain('Operator');
        expect(wrapper.text()).toContain('system links');
    });

    it('gives a brand user no Operator section', () => {
        const wrapper = mountDashboard({
            operatorUser: false,
            brandName: 'Mine',
        });

        expect(wrapper.find('#dashboard-zone-operator').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Operator');
    });
});
