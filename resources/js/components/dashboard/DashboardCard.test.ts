// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import DashboardCard from './DashboardCard.vue';

/**
 * The frame every dashboard card draws in (#503): it fetches its endpoint
 * with the period and shows skeleton, error, empty or content; a live card
 * refreshes every 60 s while an event of the selected brand runs, and not
 * in a background tab.
 */
const page = vi.hoisted(() => ({
    props: {
        admin: {
            selection: {
                brandId: null as string | null,
                running: [] as {
                    id: string;
                    name: string;
                    brandId: string;
                    slug: string;
                }[],
            },
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const fetchMock = vi.fn();
let visibility: DocumentVisibilityState = 'visible';

function answer(body: unknown, ok = true): void {
    fetchMock.mockResolvedValue({ ok, json: async () => body });
}

function mountCard(props: Record<string, unknown> = {}) {
    return mount(DashboardCard, {
        props: {
            title: 'Mails sent',
            endpoint: '/admin/dashboard/messaging/mails-sent',
            period: 'period=30d',
            ...props,
        },
        slots: {
            default: (({ data }: { data: { n: number } }) =>
                h('span', { 'data-test': 'content' }, String(data.n))) as never,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('DashboardCard', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        page.props.admin.selection.brandId = null;
        page.props.admin.selection.running = [];
        visibility = 'visible';
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => visibility,
        });
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('shows a skeleton, asks its endpoint with the period, then shows the content', async () => {
        answer({ n: 7 });
        const wrapper = mountCard();

        expect(wrapper.find('[data-test="card-loading"]').exists()).toBe(true);
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/messaging/mails-sent?period=30d',
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        expect(wrapper.find('[data-test="content"]').text()).toBe('7');
        expect(wrapper.text()).toContain('Mails sent');
    });

    it('says when it could not load and loads again on retry', async () => {
        answer({}, false);
        const wrapper = mountCard();
        await vi.advanceTimersByTimeAsync(0);

        expect(wrapper.find('[data-test="card-error"]').text()).toContain(
            'Could not load this card.',
        );

        answer({ n: 3 });
        await wrapper.find('[data-test="card-error"] button').trigger('click');
        await vi.advanceTimersByTimeAsync(0);

        expect(wrapper.find('[data-test="content"]').text()).toBe('3');
    });

    it('keeps the last good data and shows a small error line when a refresh fails', async () => {
        page.props.admin.selection.brandId = 'brand-a';
        page.props.admin.selection.running = [
            { id: 'e1', name: 'LAN', brandId: 'brand-a', slug: 'lan' },
        ];
        answer({ n: 5 });
        const wrapper = mountCard({ live: true });
        await vi.advanceTimersByTimeAsync(0);
        expect(wrapper.find('[data-test="content"]').text()).toBe('5');

        answer({}, false);
        await vi.advanceTimersByTimeAsync(60_000);

        expect(wrapper.find('[data-test="card-error"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="content"]').text()).toBe('5');
        expect(
            wrapper.find('[data-test="card-refresh-error"]').text(),
        ).toContain('Could not refresh this card.');

        answer({ n: 6 });
        await vi.advanceTimersByTimeAsync(60_000);

        expect(wrapper.find('[data-test="card-refresh-error"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="content"]').text()).toBe('6');
    });

    it('shows the empty text when the card says there is nothing', async () => {
        answer({ n: 0 });
        const wrapper = mountCard({
            isEmpty: (data: { n: number }) => data.n === 0,
            emptyText: 'No mail sent.',
        });
        await vi.advanceTimersByTimeAsync(0);

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No mail sent.',
        );
        expect(wrapper.find('[data-test="content"]').exists()).toBe(false);
    });

    it('refreshes a live card every minute while an event of the selected brand runs, paused when hidden', async () => {
        page.props.admin.selection.brandId = 'brand-a';
        page.props.admin.selection.running = [
            { id: 'e1', name: 'LAN', brandId: 'brand-a', slug: 'lan' },
        ];
        answer({ n: 1 });
        mountCard({ live: true });
        await vi.advanceTimersByTimeAsync(0);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(60_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        visibility = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(180_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('does not refresh when the running event belongs to another brand, or the card is not live', async () => {
        page.props.admin.selection.brandId = 'brand-a';
        page.props.admin.selection.running = [
            { id: 'e2', name: 'Other', brandId: 'brand-b', slug: 'other' },
        ];
        answer({ n: 1 });
        mountCard({ live: true });
        mountCard({ live: false });
        await vi.advanceTimersByTimeAsync(180_000);

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });
});
