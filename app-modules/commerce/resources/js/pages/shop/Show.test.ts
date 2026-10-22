// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Show from './Show.vue';

/**
 * GitLab #453: a variant label with the price and the § 19 note made the raw
 * select wider than a phone, dragging the whole page sideways. jsdom has no
 * layout, so this pins the structure that prevents it: the select carries the
 * width classes and its grid track may shrink.
 */
const pageProps = vi.hoisted(() => ({
    auth: { user: null } as { user: unknown },
    errors: {} as Record<string, string>,
    cart: { holdMinutes: 15 },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: ['href'],
        render() {
            return h('a', { href: this.href }, this.$slots.default?.());
        },
    }),
    router: { post: vi.fn() },
    usePage: () => ({ props: pageProps }),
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
        fulfillmentType: 'none',
        pickupPointName: null,
        pickupPointMissing: false,
        ...overrides,
    };
}

function mountShow(product: Product, pickupAddress: string[] = []) {
    return mount(Show, {
        props: { currency: 'EUR', product, pickupAddress },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Heading: true },
        },
    });
}

describe('shop product page', () => {
    beforeEach(() => {
        pageProps.auth.user = null;
        pageProps.errors = {};
    });

    it('names the way out when the ticket rule refuses the goods', () => {
        pageProps.auth.user = { id: 'u1' };
        pageProps.errors = {
            quantity: 'Needs a ticket in your own name.',
            ticketsUrl: '/my/tickets',
        };
        const wrapper = mountShow(
            productWith({
                fulfillmentType: 'pickup_at_event',
                pickupPointName: 'Infopoint',
            }),
        );

        const link = wrapper.get('[data-test="tickets-link"]');

        expect(link.attributes('href')).toBe('/my/tickets');
        expect(link.text()).toBe('Open My tickets');
        // The hint in the note says it before anybody is refused.
        expect(wrapper.text()).toContain('under “My tickets”');
    });

    it('offers no ticket link without that refusal', () => {
        pageProps.auth.user = { id: 'u1' };
        pageProps.errors = { quantity: 'Not enough stock remains.' };
        const wrapper = mountShow(productWith());

        expect(wrapper.find('[data-test="tickets-link"]').exists()).toBe(false);
    });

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

    it('names the pickup point of goods collected at the event', () => {
        const wrapper = mountShow(
            productWith({
                fulfillmentType: 'pickup_at_event',
                pickupPointName: 'Infopoint',
            }),
        );

        const note = wrapper.find('[data-test="fulfillment-note"]');

        expect(note.exists()).toBe(true);
        expect(note.text()).toContain('Collected at the event, at “:point”.');
        expect(
            wrapper.find('select#shop-variant').attributes('disabled'),
        ).toBeUndefined();
    });

    it('closes the form while the event has no pickup point', () => {
        const wrapper = mountShow(
            productWith({
                fulfillmentType: 'pickup_at_event',
                pickupPointMissing: true,
            }),
        );

        expect(wrapper.find('[data-test="fulfillment-note"]').text()).toContain(
            'Cannot be ordered yet: the event has no pickup point.',
        );
        expect(
            wrapper.find('select#shop-variant').attributes('disabled'),
        ).toBeDefined();
    });

    it('names the organiser’s address for pickup there', () => {
        const wrapper = mountShow(productWith({ fulfillmentType: 'pickup' }), [
            'SXLAN e.V.',
            'Hauptstraße 1',
            '24937 Flensburg',
        ]);

        expect(wrapper.find('[data-test="fulfillment-note"]').text()).toContain(
            'Collected at the organiser: :address.',
        );
    });

    it('says nothing about collecting for goods without a handover', () => {
        const wrapper = mountShow(productWith());

        expect(wrapper.find('[data-test="fulfillment-note"]').exists()).toBe(
            false,
        );
    });
});
