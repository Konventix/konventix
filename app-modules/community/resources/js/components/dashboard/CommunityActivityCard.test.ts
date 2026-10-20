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
import CommunityActivityCard from './CommunityActivityCard.vue';

/** Community's activity card wraps the shared count-trend card with its wording. */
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

describe('CommunityActivityCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows its title and the active-members column', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                timezone: 'UTC',
                bucket: 'day',
                buckets: ['2026-10-16', '2026-10-17'],
                total: 3,
                series: [
                    { brandId: 'a', brandName: 'Brand A', values: [1, 2] },
                ],
                breakdown: [
                    { brandId: 'a', brandName: 'Brand A', count: 3, extra: 40 },
                ],
            }),
        });
        const wrapper = mount(CommunityActivityCard, {
            props: {
                endpoint: '/admin/dashboard/community/activity',
                period: 'period=30d',
            },
            global: { mocks: { $t: (key: string) => key } },
        });
        await flushPromises();

        expect(wrapper.text()).toContain('Posts');
        expect(wrapper.find('[data-test="counts-breakdown"]').text()).toContain(
            'Active members',
        );
        expect(wrapper.text()).toContain('40');
    });
});
