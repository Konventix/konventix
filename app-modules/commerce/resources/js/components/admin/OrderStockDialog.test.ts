// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';

/**
 * The stock dialog (#190): one checkbox per product line, nothing ticked by
 * default, only ticked lines (with their releasable quantity) are posted, and
 * a server refusal under `order` is shown at the top of the form.
 */
const posts: { url: string; payload: Record<string, unknown> }[] = [];
let formState: Record<string, unknown>;

vi.mock('@inertiajs/vue3', () => ({
    useForm: <T extends Record<string, unknown>>(initial: T) => {
        let transformer = (data: Record<string, unknown>) => data;
        const form = reactive({
            ...(structuredClone(initial) as T),
            errors: {} as Record<string, string>,
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform: (fn: typeof transformer) => {
                transformer = fn;

                return form;
            },
            post: (url: string) => {
                posts.push({
                    url,
                    payload: transformer({
                        stockReleases: (form as Record<string, unknown>)
                            .stockReleases,
                        handedOut: (form as Record<string, unknown>).handedOut,
                    }),
                });
            },
        });
        formState = form;

        return form;
    },
}));
vi.mock('@/routes/admin/orders', () => ({
    cancelReversed: (id: string) => ({ url: `/orders/${id}/cancel-reversed` }),
    returnStock: (id: string) => ({ url: `/orders/${id}/return-stock` }),
}));
vi.mock('@/components/ui/dialog', () => {
    const passthrough = (name: string) =>
        defineComponent({
            name,
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        });

    return {
        Dialog: passthrough('Dialog'),
        DialogContent: passthrough('DialogContent'),
        DialogDescription: passthrough('DialogDescription'),
        DialogHeader: passthrough('DialogHeader'),
        DialogTitle: passthrough('DialogTitle'),
    };
});
vi.mock('@/components/ui/checkbox', () => ({
    Checkbox: defineComponent({
        props: ['id', 'modelValue'],
        emits: ['update:model-value'],
        setup:
            (props, { emit }) =>
            () =>
                h('input', {
                    type: 'checkbox',
                    id: props.id,
                    checked: props.modelValue,
                    onChange: (event: Event) =>
                        emit(
                            'update:model-value',
                            (event.target as HTMLInputElement).checked,
                        ),
                }),
    }),
}));

import OrderStockDialog from './OrderStockDialog.vue';

const line = (id: string, over: Record<string, unknown> = {}) => ({
    id,
    label: `Item ${id}`,
    stockReleasable: 2,
    ...over,
});

function mountDialog(
    mode: 'cancel' | 'return' = 'cancel',
    lines: unknown[] = [line('l1'), line('l2')],
) {
    return mount(OrderStockDialog, {
        props: { open: true, mode, orderId: 'o1', lines } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('OrderStockDialog', () => {
    beforeEach(() => {
        posts.length = 0;
    });

    it('renders one unchecked checkbox per releasable product line', () => {
        const wrapper = mountDialog('cancel', [
            line('l1'),
            line('l2'),
            line('fee', { stockReleasable: 0 }),
        ]);

        const boxes = wrapper.findAll('input[type="checkbox"]');

        expect(boxes).toHaveLength(2);
        expect(
            boxes.every((box) => !(box.element as HTMLInputElement).checked),
        ).toBe(true);
    });

    it('posts only the ticked lines with their quantities', async () => {
        const wrapper = mountDialog('cancel', [
            line('l1'),
            line('l2', { stockReleasable: 3 }),
        ]);

        await wrapper.find('#order-stock-l2').setValue(true);
        await wrapper.find('form').trigger('submit');

        expect(posts).toHaveLength(1);
        expect(posts[0].url).toBe('/orders/o1/cancel-reversed');
        expect(posts[0].payload.stockReleases).toEqual([
            { orderLineId: 'l2', quantity: 3 },
        ]);
    });

    it('posts no lines when nothing is ticked on a cancel', async () => {
        const wrapper = mountDialog('cancel');

        await wrapper.find('form').trigger('submit');

        expect(posts[0].payload.stockReleases).toEqual([]);
    });

    it('offers the handed-out box and posts to return-stock in return mode', async () => {
        const wrapper = mountDialog('return');
        const submit = wrapper.find('button[type="submit"]');

        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.find('#order-stock-handed-out').setValue(true);

        expect(formState.handedOut).toBe(true);
        expect(
            wrapper.find('button[type="submit"]').attributes('disabled'),
        ).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        expect(posts[0].url).toBe('/orders/o1/return-stock');
        expect(posts[0].payload.handedOut).toBe(true);
    });

    it('shows the server refusal under the order key', async () => {
        const wrapper = mountDialog('return');

        (formState.errors as Record<string, string>).order =
            'This order has no stock waiting to be put back.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'This order has no stock waiting to be put back.',
        );
    });
});
