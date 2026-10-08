// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * The cart's code block and money block (spec §12 "Vitest: code field,
 * 'Available for you', totals block"), against an Inertia stub.
 */
const inertia = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
    post: vi.fn(),
    delete: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { errors: inertia.errors } }),
    router: { post: inertia.post, delete: inertia.delete },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/routes/commerce/cart/coupons', () => ({
    store: () => ({ url: '/cart/coupons' }),
    destroy: (id: string) => ({ url: `/cart/coupons/${id}` }),
}));
vi.mock('@/lib/datetime', () => ({
    formatDate: (value: string) => `on ${value.slice(0, 10)}`,
}));

import CartCoupons from './CartCoupons.vue';
import CartTotals from './CartTotals.vue';

function t(key: string, replace: Record<string, string> = {}): string {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

type CouponsProps = {
    coupons: Konventix.Commerce.Data.CartCouponData[];
    availableCoupons: Konventix.Commerce.Data.AvailableCouponData[];
    droppedCoupons: Konventix.Commerce.Data.DroppedCouponData[];
    acceptsCodes: boolean;
    currency: string;
};

function mountCoupons(props: Partial<CouponsProps> = {}) {
    const defaults: CouponsProps = {
        coupons: [],
        availableCoupons: [],
        droppedCoupons: [],
        acceptsCodes: true,
        currency: 'EUR',
    };

    return mount(CartCoupons, {
        props: { ...defaults, ...props },
        global: { mocks: { $t: t } },
    });
}

beforeEach(() => {
    inertia.errors = {};
    inertia.post.mockReset();
    inertia.delete.mockReset();
});

describe('CartCoupons', () => {
    it('renders nothing for a brand without codes and nothing applied', () => {
        const wrapper = mountCoupons({ acceptsCodes: false });

        expect(wrapper.find('[data-test="cart-coupons"]').exists()).toBe(false);
    });

    it('posts the typed code', async () => {
        const wrapper = mountCoupons();

        await wrapper.find('input').setValue('sommer24');
        await wrapper.find('form').trigger('submit');

        expect(inertia.post).toHaveBeenCalledWith(
            '/cart/coupons',
            { code: 'sommer24' },
            expect.any(Object),
        );
    });

    it('offers a personal code with one click, even without the field', async () => {
        const wrapper = mountCoupons({
            acceptsCodes: false,
            availableCoupons: [
                {
                    code: 'SUMMER-AB12',
                    name: 'Summer guests',
                    summary: '15 % off',
                    validUntil: '2026-12-31T23:00:00+00:00',
                },
            ],
        });

        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.text()).toContain('Available for you');
        expect(wrapper.text()).toContain('Summer guests');
        expect(wrapper.text()).toContain('15 % off');
        expect(wrapper.text()).toContain('valid until on 2026-12-31');

        await wrapper.find('[aria-label="Apply SUMMER-AB12"]').trigger('click');

        expect(inertia.post).toHaveBeenCalledWith(
            '/cart/coupons',
            { code: 'SUMMER-AB12' },
            expect.any(Object),
        );
    });

    it('removes an applied code', async () => {
        const wrapper = mountCoupons({
            coupons: [
                {
                    id: '01JABCDEFGHJKMNPQRSTVWXYZ0',
                    code: 'WEEKEND',
                    name: 'Weekend deal',
                    discountGross: '5.95',
                },
            ],
        });

        await wrapper
            .find('[aria-label="Remove code WEEKEND"]')
            .trigger('click');

        expect(inertia.delete).toHaveBeenCalledWith(
            '/cart/coupons/01JABCDEFGHJKMNPQRSTVWXYZ0',
            expect.any(Object),
        );
    });

    it('says why a code was removed', () => {
        const wrapper = mountCoupons({
            droppedCoupons: [{ code: 'OLD', reason: 'This code has expired.' }],
        });

        expect(wrapper.text()).toContain(
            'The code OLD was removed: This code has expired.',
        );
    });

    it('links a refusal to the field', () => {
        inertia.errors = { code: 'This code is not valid.' };

        const wrapper = mountCoupons();
        const input = wrapper.find('input');

        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('aria-describedby')).toBe('cart-code-error');
        expect(wrapper.find('#cart-code-error').text()).toBe(
            'This code is not valid.',
        );
    });
});

describe('CartTotals', () => {
    it('shows the list subtotal, one row per code and the total', () => {
        const wrapper = mount(CartTotals, {
            props: {
                subtotalGross: '83.30',
                coupons: [
                    {
                        id: 'a',
                        code: 'WEEKEND',
                        name: 'Weekend deal',
                        discountGross: '5.95',
                    },
                    {
                        id: 'b',
                        code: 'MERCH',
                        name: 'Merch',
                        discountGross: '2.38',
                    },
                ],
                totalTax: '11.97',
                totalGross: '74.97',
                currency: 'EUR',
                smallBusinessScheme: false,
            },
            global: { mocks: { $t: t } },
        });

        const rows = wrapper.findAll('[data-test="cart-totals-coupon"]');

        expect(wrapper.text()).toContain('83.30 EUR');
        expect(rows).toHaveLength(2);
        expect(rows[0]?.text()).toContain('Discount (WEEKEND)');
        expect(rows[0]?.text()).toContain('−5.95 EUR');
        expect(wrapper.text()).toContain('74.97 EUR');
    });
});
