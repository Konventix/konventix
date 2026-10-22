// @vitest-environment jsdom
import { renderToString } from '@vue/server-renderer';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createSSRApp, defineComponent, h } from 'vue';

/**
 * The cart's billing fields in the **server render** (#4, #180, #619): a
 * refused field arrives as markup tied to its message — `aria-invalid`,
 * `aria-describedby` and the error paragraph — whether the fields stand on
 * their own (no account to choose) or sit in the choice list's `details`
 * slot, and an invoice refused for its address comes back with the invoice
 * ticked and its fields showing. `CartCheckoutTest`'s SSR case pins the same
 * markup against the real SSR process in the pipeline.
 */
const pageProps = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: ['href'],
        render() {
            return h('a', { href: this.href }, this.$slots.default?.());
        },
    }),
    router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    usePage: () => ({ props: pageProps }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/routes/commerce/cart', () => ({
    choose: () => ({ url: '/cart/choose' }),
}));
vi.mock('@/routes/commerce/cart/lines', () => ({
    destroy: (id: string) => ({ url: `/cart/lines/${id}` }),
    update: (id: string) => ({ url: `/cart/lines/${id}` }),
    restore: (id: string) => ({ url: `/cart/lines/${id}/restore` }),
}));
vi.mock('@/routes/commerce/cart/coupons', () => ({
    store: () => ({ url: '/cart/coupons' }),
    destroy: (id: string) => ({ url: `/cart/coupons/${id}` }),
}));
vi.mock('@/routes/commerce/shop', () => ({
    index: () => ({ url: '/shop' }),
}));

import Show from './Show.vue';

type Cart = Konventix.Commerce.Data.CartData;
type Account = Konventix.Commerce.Data.CheckoutAccountData;

const stripe: Account = { id: 'acc-stripe', provider: 'stripe', label: 'Card' };
const invoice: Account = {
    id: 'invoice',
    provider: 'invoice',
    label: 'Invoice (payable within 14 days)',
};

function cartWith(overrides: Partial<Cart>): Cart {
    return {
        lines: [
            {
                id: 'line-1',
                kind: 'registration',
                label: 'Season Pass',
                quantity: 1,
                unitAmountNet: '211.00',
                unitAmountGross: '251.09',
                lineGross: '251.09',
                canChangeQuantity: false,
                maxQuantity: null,
                url: null,
                ageRestriction: null,
                preOrderClosed: false,
            },
        ],
        removedLines: [],
        totalNet: '211.00',
        totalTax: '40.09',
        totalGross: '251.09',
        currency: 'EUR',
        expiresAt: null,
        accounts: [],
        billingAddressRequired: true,
        smallBusinessScheme: false,
        subtotalGross: '251.09',
        coupons: [],
        availableCoupons: [],
        droppedCoupons: [],
        acceptsCodes: false,
        zeroTotal: false,
        expiredRecently: false,
        fulfillment: null,
        fulfillmentProblem: null,
        fulfillmentProblemUrl: null,
        transferNotice: null,
        paymentMethodsProblem: null,
        defaultChoice: null,
        ...overrides,
    };
}

const interpolate = (
    key: string,
    replacements: Record<string, string> = {},
): string =>
    Object.entries(replacements).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );

async function serverRender(cart: Cart): Promise<string> {
    const app = createSSRApp(Show, { cart });
    app.config.globalProperties.$t = interpolate;

    return renderToString(app);
}

function inputOf(html: string, id: string): string | null {
    return html.match(new RegExp(`<input[^>]*id="${id}"[^>]*>`))?.[0] ?? null;
}

describe('cart/Show billing fields in the server render', () => {
    beforeEach(() => {
        pageProps.errors = {};
    });

    it('links a refused field to its message where no account is on offer', async () => {
        pageProps.errors = {
            billingAddressLine: 'Enter the street and number.',
        };

        const html = await serverRender(cartWith({ accounts: [] }));
        const refused = inputOf(html, 'billingAddressLine');

        expect(refused).not.toBeNull();
        expect(refused).toContain('aria-invalid="true"');
        expect(refused).toContain(
            'aria-describedby="billingAddressLine-error"',
        );
        expect(html).toMatch(
            /<p[^>]*id="billingAddressLine-error"[^>]*>\s*Enter the street and number\.\s*<\/p>/,
        );

        const untouched = inputOf(html, 'billingCity');

        expect(untouched).not.toBeNull();
        expect(untouched).not.toMatch(/\saria-invalid=/);
        expect(untouched).not.toMatch(/\saria-describedby=/);
    });

    it('renders the fields inside the choice list, before Continue, when an account is on offer', async () => {
        pageProps.errors = { billingCity: 'Enter the city.' };

        const html = await serverRender(
            cartWith({ accounts: [stripe], defaultChoice: stripe.id }),
        );

        expect(inputOf(html, 'billingCity')).toContain('aria-invalid="true"');
        expect(html.indexOf('id="billingCity"')).toBeLessThan(
            html.indexOf('data-test="payment-choice-continue"'),
        );
        // The invoice's own two fields belong to the invoice only.
        expect(inputOf(html, 'billingVatId')).toBeNull();
    });

    it('asks for no address below the ceiling until invoice is ticked', async () => {
        const html = await serverRender(
            cartWith({
                billingAddressRequired: false,
                accounts: [stripe, invoice],
                defaultChoice: stripe.id,
            }),
        );

        expect(inputOf(html, 'billingAddressLine')).toBeNull();
    });

    it('shows the invoice fields when invoice is the ticked default', async () => {
        const html = await serverRender(
            cartWith({
                billingAddressRequired: false,
                accounts: [stripe, invoice],
                defaultChoice: 'invoice',
            }),
        );

        expect(inputOf(html, 'billingAddressLine')).not.toBeNull();
        expect(inputOf(html, 'billingOrganizationName')).not.toBeNull();
        expect(inputOf(html, 'billingVatId')).not.toBeNull();
    });

    it('comes back from a refused invoice with the invoice ticked and its fields refused', async () => {
        pageProps.errors = {
            billingPostalCode:
                'Paying by invoice needs your full billing address.',
        };

        const html = await serverRender(
            cartWith({
                billingAddressRequired: false,
                accounts: [stripe, invoice],
                defaultChoice: stripe.id,
            }),
        );

        expect(html).toMatch(/<input[^>]*value="invoice"[^>]*checked/);
        expect(inputOf(html, 'billingPostalCode')).toContain(
            'aria-describedby="billingPostalCode-error"',
        );
        expect(inputOf(html, 'billingVatId')).not.toBeNull();
    });
});
