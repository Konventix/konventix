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
import GalleryUploadsCard from './GalleryUploadsCard.vue';

/** Gallery's uploads card wraps the shared count-trend card with its wording. */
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

describe('GalleryUploadsCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows its title', async () => {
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
                breakdown: [{ brandId: 'a', brandName: 'Brand A', count: 3 }],
            }),
        });
        const wrapper = mount(GalleryUploadsCard, {
            props: {
                endpoint: '/admin/dashboard/gallery/uploads',
                period: 'period=30d',
            },
            global: { mocks: { $t: (key: string) => key } },
        });
        await flushPromises();

        expect(wrapper.text()).toContain('Images uploaded');
    });
});
