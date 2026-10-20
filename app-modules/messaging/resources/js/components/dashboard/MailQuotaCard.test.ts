// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vitest';
import MailQuotaCard from './MailQuotaCard.vue';

/**
 * Messaging's operator-zone card (step-5 R70): the shared budget once with
 * its brands, one budget per own transport, and its own empty wording.
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe(): void {}
        unobserve(): void {}
        disconnect(): void {}
    } as unknown as typeof ResizeObserver;
});

const fetchMock = vi.fn();

const shared = {
    key: 'default',
    label: 'Shared budget',
    shared: true,
    brandNames: ['Brand A', 'Brand B'],
    hourUsed: 3,
    hourLimit: 100,
    dayUsed: 40,
    dayLimit: 500,
    timezone: 'UTC',
};

const own = {
    key: 'brand-c',
    label: 'Brand C',
    shared: false,
    brandNames: ['Brand C'],
    hourUsed: 1,
    hourLimit: 20,
    dayUsed: 2,
    dayLimit: 200,
    timezone: 'Europe/Berlin',
};

function mountCard() {
    return mount(MailQuotaCard, {
        props: {
            endpoint: '/admin/dashboard/messaging/mail-quota',
            period: '',
            live: false,
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('MailQuotaCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows a shared budget once with its brands named', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ budgets: [shared] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="mail-budget"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('Used by Brand A, Brand B');
        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(2);
    });

    it('shows a brand with its own transport as its own budget', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ budgets: [shared, own] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="mail-budget"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand C');
        expect(wrapper.text()).not.toContain('Used by Brand C');
    });

    it('says so when there is no budget', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ budgets: [] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.text()).toContain('No sending budget.');
        expect(wrapper.find('[data-test="mail-budget"]').exists()).toBe(false);
    });
});
