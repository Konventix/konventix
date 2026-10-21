// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Show from './Show.vue';

/**
 * GitLab #453: a variant label with the price and the § 19 note made the raw
 * select wider than a phone, dragging the whole page sideways. jsdom has no
 * layout, so this pins the structure that prevents it: the select carries the
 * width classes and its grid track may shrink.
 */
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { post: vi.fn() },
    usePage: () => ({
        props: { auth: { user: null }, errors: {}, cart: { holdMinutes: 15 } },
    }),
}));

vi.mock('@/routes', () => ({ login: () => ({ url: '/login' }) }));
vi.mock('@/routes/commerce/cart/lines', () => ({
    store: () => ({ url: '/cart/lines' }),
}));

const longLabel =
    'Tasse mit extra langem Aufdruck und Sonderfarbe - 15,00 EUR keine USt. berechnet (§ 19 UStG)';

type Product = Konventix.Commerce.Data.ShopProductData;

function productWith(overrides: Partial<Product> = {}): Product {
    return {
        id: 'p1',
        name: 'Tasse',
        slug: 'tasse',
        description: null,
        imageUrl: null,
        unitAmountNet: '15.00',
        unitAmountGross: '15.00',
        priceDisplay: 'gross',
        smallBusinessScheme: true,
        soldOut: false,
        variants: [
            {
                id: 'v1',
                label: longLabel,
                unitAmountNet: '15.00',
                unitAmountGross: '15.00',
                remaining: 5,
                depositNet: null,
                depositGross: null,
            },
        ],
        category: null,
        ageRestriction: 'none',
        preOrderDeadlineAt: null,
        preOrderClosed: false,
        depositNet: null,
        depositGross: null,
        ...overrides,
    };
}

function mountShow(product: Product) {
    return mount(Show, {
        props: { currency: 'EUR', product },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Heading: true },
        },
    });
}

describe('shop product page', () => {
    it('keeps a very long variant label inside the card', () => {
        const wrapper = mountShow(productWith());
        const select = wrapper.find('select#shop-variant');

        expect(select.exists()).toBe(true);
        expect(select.text()).toContain('§ 19 UStG');
        expect(select.classes()).toEqual(
            expect.arrayContaining(['w-full', 'min-w-0', 'max-w-full']),
        );
        expect(select.element.parentElement?.className).toContain(
            'grid-cols-[minmax(0,1fr)]',
        );
    });

    it('marks a youth-protected product', () => {
        const wrapper = mountShow(productWith({ ageRestriction: '18' }));

        expect(wrapper.find('[data-test="age-restriction"]').text()).toContain(
            '18+',
        );
        expect(wrapper.find('[data-test="age-note"]').exists()).toBe(true);
    });

    it('shows no age mark for an unrestricted product', () => {
        const wrapper = mountShow(productWith());

        expect(wrapper.find('[data-test="age-restriction"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="age-note"]').exists()).toBe(false);
    });

    it('closes the form once the pre-order deadline has passed', () => {
        const wrapper = mountShow(
            productWith({
                preOrderDeadlineAt: '2026-11-10T20:00:00+00:00',
                preOrderClosed: true,
            }),
        );

        expect(
            wrapper.find('[data-test="pre-order-deadline"]').text(),
        ).toContain('Pre-orders closed on');
        expect(
            wrapper.find('select#shop-variant').attributes('disabled'),
        ).toBeDefined();
    });

    it('says a variant carries a deposit', () => {
        const wrapper = mountShow(
            productWith({
                variants: [
                    {
                        id: 'v1',
                        label: '0,33 l',
                        unitAmountNet: '1.00',
                        unitAmountGross: '1.19',
                        remaining: 5,
                        depositNet: '0.21',
                        depositGross: '0.25',
                    },
                ],
            }),
        );

        expect(wrapper.find('[data-test="deposit-note"]').exists()).toBe(true);
    });
});
