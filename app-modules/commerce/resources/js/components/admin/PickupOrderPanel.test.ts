// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * One pickup order at the counter (F5d, D-COM-23, D-COM-24, D-COM-33): what is
 * offered follows what is left, the handover sends a quantity per line with
 * the age confirmation, a restricted line is never sent without it, the
 * ticket hint says it is only a hint, and the panel keeps what was typed
 * across a refresh unless the line changed under it.
 */
const { interpolate, post } = vi.hoisted(() => ({
    interpolate: (
        key: string,
        replacements: Record<string, string> = {},
    ): string =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
    post: vi.fn(),
}));

vi.mock('laravel-vue-i18n', () => ({ trans: interpolate }));
vi.mock('@inertiajs/vue3', () => ({ router: { post } }));
vi.mock('@/routes/admin/events/pickups', () => ({
    handOver: (args: { event: string; order: string }) => ({
        url: `/events/${args.event}/pickups/orders/${args.order}/hand-over`,
    }),
    prepare: (args: { event: string; order: string }) => ({
        url: `/events/${args.event}/pickups/orders/${args.order}/prepare`,
    }),
}));
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string | null) => `at ${value}`,
}));

import PickupOrderPanel from './PickupOrderPanel.vue';

type Order = Konventix.Commerce.Data.PickupOrderData;
type Line = Konventix.Commerce.Data.PickupLineData;

function line(overrides: Partial<Line> = {}): Line {
    return {
        orderLineId: 'l1',
        label: 'Club Mate',
        quantity: 6,
        handedOverQuantity: 0,
        creditedQuantity: 0,
        leftQuantity: 6,
        status: 'paid',
        minimumAge: null,
        preparedAt: null,
        handedOverAt: null,
        ...overrides,
    };
}

function order(overrides: Partial<Order> = {}): Order {
    const lines = overrides.lines ?? [line()];

    return {
        orderId: 'o1',
        orderReference: 'ABCD1234',
        pickupCode: 'K7QM-4XWD',
        fulfillmentType: 'pickup_at_event',
        eventId: 'e1',
        paidAt: '2026-10-21T10:00:00+00:00',
        buyerName: 'Erika Musterfrau',
        buyerUsername: null,
        ticketCheckedIn: false,
        lines,
        open: lines.some((l) => l.leftQuantity > 0),
        progress: 'paid',
        minimumAge: null,
        ...overrides,
    };
}

const mountPanel = (value: Order) =>
    mount(PickupOrderPanel, {
        props: { eventId: 'e1', order: value },
        global: { mocks: { $t: interpolate } },
    });

const lastPost = () => {
    const call = post.mock.calls.at(-1)!;

    return {
        url: call[0] as string,
        data: call[1] as Record<string, unknown>,
        options: call[2] as {
            onSuccess?: () => void;
            onError: (bag: Record<string, string>) => void;
            onFinish: () => void;
        },
    };
};

describe('PickupOrderPanel', () => {
    beforeEach(() => post.mockReset());

    it('shows the buyer, the code and the ticket hint as only a hint', () => {
        const wrapper = mountPanel(order());

        expect(wrapper.text()).toContain('Erika Musterfrau');
        expect(wrapper.get('[data-test="panel-code"]').text()).toBe(
            'K7QM-4XWD',
        );
        expect(wrapper.get('[data-test="ticket-hint"]').text()).toContain(
            'Erika Musterfrau holds the ticket and is not checked in yet.',
        );
        expect(wrapper.get('[data-test="ticket-hint"]').text()).toContain(
            'whoever shows the code collects the goods',
        );
        // The hint never blocks: the handover button is there all the same.
        expect(wrapper.find('[data-test="hand-over"]').exists()).toBe(true);
    });

    it('says when no ticket is tied to the order', () => {
        const wrapper = mountPanel(order({ ticketCheckedIn: null }));

        expect(wrapper.get('[data-test="ticket-hint"]').text()).toContain(
            'No ticket is tied to this order.',
        );
    });

    it('hands over everything that is left by default, one request with a quantity per line', async () => {
        const wrapper = mountPanel(
            order({
                lines: [
                    line({
                        orderLineId: 'a',
                        leftQuantity: 4,
                        quantity: 6,
                        handedOverQuantity: 2,
                    }),
                    line({ orderLineId: 'b', leftQuantity: 3, quantity: 3 }),
                ],
            }),
        );

        await wrapper.get('form').trigger('submit');

        const sent = lastPost();

        expect(sent.url).toBe('/events/e1/pickups/orders/o1/hand-over');
        expect(sent.data).toEqual({
            lines: [
                { orderLineId: 'a', quantity: 4 },
                { orderLineId: 'b', quantity: 3 },
            ],
            ageConfirmed: false,
        });
    });

    it('hands over part of a line and leaves a line out at zero', async () => {
        const wrapper = mountPanel(
            order({
                lines: [
                    line({ orderLineId: 'a', leftQuantity: 6 }),
                    line({ orderLineId: 'b', leftQuantity: 3, quantity: 3 }),
                ],
            }),
        );
        const quantities = wrapper.findAll('[data-test="quantity"]');

        await quantities[0]!.setValue('2');
        await quantities[1]!.setValue('0');
        await wrapper.get('form').trigger('submit');

        expect(lastPost().data.lines).toEqual([
            { orderLineId: 'a', quantity: 2 },
        ]);
    });

    it('never offers more than is left, and the steppers stop at the ends', async () => {
        const wrapper = mountPanel(
            order({ lines: [line({ leftQuantity: 3, quantity: 3 })] }),
        );
        const input = wrapper.get('[data-test="quantity"]');

        await input.setValue('9');
        await flushPromises();
        expect((input.element as HTMLInputElement).value).toBe('3');
        expect(
            wrapper.get('[data-test="more"]').attributes('disabled'),
        ).toBeDefined();

        await wrapper.get('[data-test="less"]').trigger('click');
        await wrapper.get('[data-test="less"]').trigger('click');
        await wrapper.get('[data-test="less"]').trigger('click');

        expect((input.element as HTMLInputElement).value).toBe('0');
        expect(
            wrapper.get('[data-test="less"]').attributes('disabled'),
        ).toBeDefined();
    });

    it('asks nothing without a restricted line, and does not send a restricted one without the confirmation (D-COM-33)', async () => {
        const wrapper = mountPanel(
            order({ lines: [line({ orderLineId: 'beer', minimumAge: 16 })] }),
        );

        expect(wrapper.find('[data-test="age-confirmation"]').exists()).toBe(
            true,
        );
        expect(wrapper.get('[data-test="age-confirmation"]').text()).toContain(
            'at least 16 years old',
        );

        await wrapper.get('form').trigger('submit');

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.get('[data-test="panel-error"]').text()).toBe(
            'Confirm that the person collecting is at least 16 years old.',
        );

        await wrapper
            .get('[data-test="age-confirmation"] button')
            .trigger('click');
        await wrapper.get('form').trigger('submit');

        expect(lastPost().data).toEqual({
            lines: [{ orderLineId: 'beer', quantity: 6 }],
            ageConfirmed: true,
        });
    });

    it('asks for the age only while a restricted line is among the units being handed over', async () => {
        const wrapper = mountPanel(
            order({
                lines: [
                    line({ orderLineId: 'beer', minimumAge: 18 }),
                    line({ orderLineId: 'water', minimumAge: null }),
                ],
            }),
        );
        const quantities = wrapper.findAll('[data-test="quantity"]');

        expect(wrapper.find('[data-test="age-confirmation"]').exists()).toBe(
            true,
        );

        await quantities[0]!.setValue('0');

        expect(wrapper.find('[data-test="age-confirmation"]').exists()).toBe(
            false,
        );

        await wrapper.get('form').trigger('submit');
        expect(lastPost().data.ageConfirmed).toBe(false);
    });

    it('sends nothing for a handover of nothing', async () => {
        const wrapper = mountPanel(
            order({ lines: [line({ leftQuantity: 2, quantity: 2 })] }),
        );

        await wrapper.get('[data-test="quantity"]').setValue('0');
        await wrapper.get('form').trigger('submit');

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.get('[data-test="panel-error"]').text()).toContain(
            'Choose at least one line',
        );
    });

    it('marks one line or all of them prepared', async () => {
        const wrapper = mountPanel(
            order({
                lines: [
                    line({ orderLineId: 'a', status: 'paid' }),
                    line({ orderLineId: 'b', status: 'prepared' }),
                    line({ orderLineId: 'c', status: 'paid' }),
                ],
            }),
        );

        // Only the unpacked lines offer it.
        const prepareButtons = wrapper.findAll('[data-test="prepare-line"]');
        expect(prepareButtons).toHaveLength(2);

        await prepareButtons[0]!.trigger('click');
        expect(lastPost().url).toBe('/events/e1/pickups/orders/o1/prepare');
        expect(lastPost().data).toEqual({ orderLineIds: ['a'] });

        // The request is over; the buttons are live again.
        lastPost().options.onFinish();
        await flushPromises();

        await wrapper.get('[data-test="prepare-all"]').trigger('click');
        expect(lastPost().data).toEqual({ orderLineIds: null });
    });

    it('offers no "prepare all" when every line is packed', () => {
        const wrapper = mountPanel(
            order({ lines: [line({ status: 'prepared' })] }),
        );

        expect(wrapper.find('[data-test="prepare-all"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="prepare-line"]').exists()).toBe(false);
    });

    it("shows the server's refusal and reports busy while a request is on its way", async () => {
        const wrapper = mountPanel(order());

        await wrapper.get('form').trigger('submit');
        expect(wrapper.emitted('update:busy')).toEqual([[true]]);

        lastPost().options.onError({
            handover: 'Only 2 of “Club Mate” are left to hand over.',
        });
        lastPost().options.onFinish();
        await flushPromises();

        expect(wrapper.get('[data-test="panel-error"]').text()).toBe(
            'Only 2 of “Club Mate” are left to hand over.',
        );
        expect(wrapper.emitted('update:busy')?.at(-1)).toEqual([false]);
    });

    it('keeps what was typed across a refresh and starts over on a line that changed', async () => {
        const wrapper = mountPanel(
            order({
                lines: [
                    line({ orderLineId: 'a', leftQuantity: 6 }),
                    line({ orderLineId: 'b', leftQuantity: 4, quantity: 4 }),
                ],
            }),
        );
        const quantities = () => wrapper.findAll('[data-test="quantity"]');

        await quantities()[0]!.setValue('2');
        await quantities()[1]!.setValue('1');

        // Another counter handed over 3 of line b; line a is as it was.
        await wrapper.setProps({
            order: order({
                lines: [
                    line({ orderLineId: 'a', leftQuantity: 6 }),
                    line({
                        orderLineId: 'b',
                        leftQuantity: 1,
                        quantity: 4,
                        handedOverQuantity: 3,
                    }),
                ],
            }),
        });

        expect((quantities()[0]!.element as HTMLInputElement).value).toBe('2');
        expect((quantities()[1]!.element as HTMLInputElement).value).toBe('1');
    });

    it('reports a finished order and offers the next one', async () => {
        const wrapper = mountPanel(
            order({
                progress: 'done',
                lines: [
                    line({
                        status: 'handed_over',
                        leftQuantity: 0,
                        handedOverQuantity: 6,
                    }),
                ],
            }),
        );

        expect(wrapper.find('[data-test="panel-complete"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('[data-test="hand-over"]').exists()).toBe(false);

        await wrapper.get('[data-test="next-order"]').trigger('click');

        expect(wrapper.emitted('next')).toHaveLength(1);
    });
});
