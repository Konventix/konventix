// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Edit from './Edit.vue';

/**
 * D-COM-34 (#597): the product editor takes the deposit gross — "Deposit
 * (gross)" on the product, "Deposit override (gross)" on a variant — and
 * sends it as `depositGross`, an emptied field as none.
 */
const puts: { url: string; payload: Record<string, unknown> }[] = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: ['href'],
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { delete: vi.fn(), on: vi.fn(() => () => undefined) },
    usePage: () => ({ props: { auth: { user: null }, errors: {} } }),
    useForm: <T extends Record<string, unknown>>(initial: T) => {
        let transformer = (data: Record<string, unknown>) => data;
        const form = reactive({
            ...(structuredClone(initial) as T),
            errors: {} as Record<string, string>,
            processing: false,
            isDirty: false,
            transform: (fn: typeof transformer) => {
                transformer = fn;

                return form;
            },
            put: (url: string) => {
                const { errors, processing, isDirty, transform, put, ...data } =
                    form as Record<string, unknown>;
                void errors;
                void processing;
                void isDirty;
                void transform;
                void put;
                puts.push({ url, payload: transformer(data) });
            },
        });

        return form;
    },
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/routes/admin/products', () => ({
    destroy: (id: string) => ({ url: `/admin/products/${id}` }),
    index: () => ({ url: '/admin/products' }),
    update: (id: string) => ({ url: `/admin/products/${id}` }),
}));
vi.mock('@/composables/useAdminCapabilities', () => ({
    useAdminCapabilities: () => ({ canManageMedia: false }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirm: vi.fn(async () => false) }),
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));
vi.mock('@/lib/datetime', () => ({
    toInstant: (value: string) => value || null,
    toLocalDateTimeInput: () => '',
}));

type Product = Konventix.Commerce.Data.ProductData;

function product(overrides: Partial<Product> = {}): Product {
    return {
        id: 'p1',
        brandId: 'b1',
        brandName: 'SXLAN',
        eventId: null,
        name: 'Club-Mate',
        slug: 'club-mate',
        description: null,
        imageMediaId: null,
        taxClass: 'standard',
        unitAmountNet: '1.85',
        priceDisplay: 'gross',
        published: true,
        variants: [
            {
                id: 'v1',
                label: '0,33 l',
                sku: null,
                unitAmountNet: null,
                stockCapacity: 200,
                position: 0,
                remaining: 200,
                depositGross: null,
            },
            {
                id: 'v2',
                label: 'Kasten 20 × 0,5 l',
                sku: null,
                unitAmountNet: '25.00',
                stockCapacity: 30,
                position: 1,
                remaining: 30,
                depositGross: '3.10',
            },
        ],
        categoryId: null,
        ageRestriction: 'none',
        preOrderDeadlineAt: null,
        depositGross: '0.25',
        fulfillmentType: 'none',
        ...overrides,
    };
}

function mountEdit(model: Product) {
    return mount(Edit, {
        props: {
            product: model,
            taxClasses: ['standard', 'reduced'],
            priceDisplays: ['gross', 'net'],
            ageRestrictions: ['none', '16', '18'],
            categories: [],
            media: [],
            events: [],
            fulfillmentTypes: [{ value: 'none', selectable: true }],
            pickupPoints: [],
            pickupAddress: [],
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                AdminPageHeader: true,
                MediaPicker: true,
                DateTimeField: true,
                ProductFulfillmentField: true,
            },
        },
    });
}

describe('product editor deposit', () => {
    beforeEach(() => {
        puts.length = 0;
    });

    it('labels the deposit fields gross', () => {
        const wrapper = mountEdit(product());

        expect(wrapper.get('label[for="product-deposit"]').text()).toBe(
            'Deposit (gross)',
        );
        expect(wrapper.get('label[for="variant-0-deposit"]').text()).toBe(
            'Deposit override (gross)',
        );
        expect(
            (wrapper.get('#product-deposit').element as HTMLInputElement).value,
        ).toBe('0.25');
        expect(
            (wrapper.get('#variant-1-deposit').element as HTMLInputElement)
                .value,
        ).toBe('3.10');
    });

    it('sends the gross deposits, an emptied field as none', async () => {
        const wrapper = mountEdit(product());

        await wrapper.get('#product-deposit').setValue('');
        await wrapper.get('form').trigger('submit');

        expect(puts).toHaveLength(1);
        expect(puts[0].payload.depositGross).toBeNull();
        expect(puts[0].payload).not.toHaveProperty('depositNet');
        expect(
            (puts[0].payload.variants as Record<string, unknown>[]).map(
                (variant) => variant.depositGross,
            ),
        ).toEqual([null, '3.10']);
    });
});
