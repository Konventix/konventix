// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

/**
 * Kasse (#360): taking cash asks first (the first tap books nothing), and the
 * ticket-status poll stops at once on a refusal (403/404/429) with a message
 * instead of asking again until the 30 s limit.
 */
const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { post, get: vi.fn() },
}));

vi.mock('@/components/admin/AdminPageHeader.vue', () => ({
    default: defineComponent({ render: () => h('header') }),
}));

vi.mock('../../../components/admin/CancelUncollectedDialog.vue', () => ({
    default: defineComponent({ render: () => null }),
}));

vi.mock('@/routes/admin/events/pos', () => ({
    index: () => ({ url: '/pos' }),
    book: () => ({ url: '/pos/book' }),
    status: () => ({ url: '/pos/status' }),
}));

vi.mock('@/routes/admin/events/attendees', () => ({
    index: () => ({ url: '/attendees' }),
}));

vi.mock('@/routes/admin/events/entrance', () => ({
    checkIn: () => ({ url: '/scanner' }),
}));

const order = {
    id: 'o1',
    reference: 'ABCD1234',
    buyerName: 'Ada',
    email: null,
    currency: 'EUR',
    totalGross: '25.00',
    reversed: false,
};

const fetchMock = vi.fn<typeof fetch>();

function render() {
    return mount(Index, {
        props: {
            event: { id: 'e1' },
            orders: [order],
            truncated: false,
            filters: { search: null },
            canCancelUncollected: false,
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
}

async function bookCash(wrapper: ReturnType<typeof render>): Promise<void> {
    await wrapper.get('[data-test="pay-cash"]').trigger('click');
    await wrapper.get('[data-test="confirm-cash-form"]').trigger('submit');
    const options = post.mock.calls[0]![2] as { onSuccess: () => void };
    options.onSuccess();
    await flushPromises();
}

describe('POS page', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        post.mockReset();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('sends no request on the first tap of cash and posts only after the confirm step', async () => {
        const wrapper = render();

        await wrapper.get('[data-test="pay-cash"]').trigger('click');

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="confirm-cash-form"]').exists()).toBe(
            true,
        );

        await wrapper.get('[data-test="confirm-cash-form"]').trigger('submit');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]![1]).toMatchObject({ method: 'cash' });

        wrapper.unmount();
    });

    it.each([403, 404, 429])(
        'stops polling and shows a message when the status answers %i',
        async (statusCode) => {
            fetchMock.mockResolvedValue({
                ok: false,
                status: statusCode,
            } as Response);
            const wrapper = render();

            await bookCash(wrapper);
            await vi.advanceTimersByTimeAsync(2000);

            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(wrapper.get('[data-test="pos-booked"]').text()).toContain(
                'The payment is booked, but the ticket status could not be checked.',
            );

            await vi.advanceTimersByTimeAsync(10000);

            expect(fetchMock).toHaveBeenCalledTimes(1);

            wrapper.unmount();
        },
    );
});
