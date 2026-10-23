// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import RegistrationTypePaymentCard from './RegistrationTypePaymentCard.vue';

/**
 * The type editor's payment card (ADR-0091 points 1–3): the axis as free /
 * paid / external, and for "paid" the method checkboxes, the default and —
 * only while invoice is ticked — the payment terms.
 */
const catalogue: Konventix.Platform.Data.PaymentMethodOptionData[] = [
    { key: 'stripe', label: 'Stripe', connected: true },
    { key: 'mollie', label: 'Mollie', connected: false },
    { key: 'unzer', label: 'Unzer', connected: false },
    { key: 'bank_transfer', label: 'Bank transfer', connected: true },
    { key: 'on_site', label: 'On site', connected: false },
    { key: 'invoice', label: 'Invoice', connected: false },
];

function mountCard(
    overrides: {
        settlement?: string;
        paymentMethods?: string[];
        defaultPaymentMethod?: string | null;
        termsFrozen?: boolean;
        errors?: Record<string, string>;
    } = {},
) {
    return mount(RegistrationTypePaymentCard, {
        props: {
            settlement: overrides.settlement ?? 'instant',
            paymentMethods: overrides.paymentMethods ?? [],
            defaultPaymentMethod: overrides.defaultPaymentMethod ?? null,
            termsDays: 14,
            axisOptions: ['free', 'paid', 'external'],
            catalogue,
            termsFrozen: overrides.termsFrozen ?? false,
            errors: overrides.errors ?? {},
            // A parent's `v-model`: the props only change when the parent
            // re-renders, which these handlers never ask for — so the card
            // must not read back what it has just emitted.
            'onUpdate:settlement': () => {},
            'onUpdate:paymentMethods': () => {},
            'onUpdate:defaultPaymentMethod': () => {},
            'onUpdate:termsDays': () => {},
        },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });
}

describe('RegistrationTypePaymentCard', () => {
    it('lists every method with a checkbox and marks the accounts the brand has not connected', () => {
        const wrapper = mountCard({ paymentMethods: ['stripe'] });

        const boxes = wrapper.findAll('[role="checkbox"]');
        expect(boxes).toHaveLength(6);
        expect(boxes[0].attributes('aria-checked')).toBe('true');
        expect(boxes[1].attributes('aria-checked')).toBe('false');

        const labelOf = (key: string) =>
            wrapper.find(`label[for="type-payment-method-${key}"]`).text();

        expect(labelOf('mollie')).toContain(
            'Not connected — offered once the brand connects it',
        );
        expect(labelOf('stripe')).not.toContain('Not connected');
        // Invoice is no account: never "not connected".
        expect(labelOf('invoice')).not.toContain('Not connected');
        expect(wrapper.find('fieldset legend').text()).toBe('Payment methods');
    });

    it('emits the ticked list in catalogue order and drops a default it no longer allows', async () => {
        const wrapper = mountCard({
            paymentMethods: ['invoice', 'stripe'],
            defaultPaymentMethod: 'stripe',
        });

        await wrapper.find('#type-payment-method-stripe').trigger('click');

        expect(wrapper.emitted('update:paymentMethods')?.at(-1)).toEqual([
            ['invoice'],
        ]);
        expect(wrapper.emitted('update:defaultPaymentMethod')?.at(-1)).toEqual([
            null,
        ]);
    });

    it('says an invoice-only type is today’s invoice type and asks for the terms', () => {
        const wrapper = mountCard({ paymentMethods: ['invoice'] });

        expect(wrapper.find('#type-settlement-hint').text()).toContain(
            'Invoice only',
        );
        expect(wrapper.find('#type-terms').exists()).toBe(true);
    });

    it('hides the terms while invoice is not ticked', () => {
        const wrapper = mountCard({ paymentMethods: ['stripe'] });

        expect(wrapper.find('#type-terms').exists()).toBe(false);
        expect(wrapper.find('#type-settlement-hint').text()).toContain(
            'goes to the cart',
        );
    });

    it('offers the brand default and, with nothing ticked, every account but invoice as the default', () => {
        const wrapper = mountCard({ paymentMethods: [] });

        const choices = wrapper
            .findAll('#type-default-payment-method option')
            .map((option) => option.text());

        expect(choices).toEqual([
            'The brand’s default',
            'Stripe',
            'Mollie',
            'Unzer',
            'Bank transfer',
            'On site',
        ]);
    });

    it('shows no methods for a free type and sends "paid" as instant', async () => {
        const wrapper = mountCard({ settlement: 'free' });

        expect(wrapper.find('fieldset').exists()).toBe(false);
        expect(wrapper.find('#type-default-payment-method').exists()).toBe(
            false,
        );

        await wrapper.find('#type-settlement').setValue('paid');

        expect(wrapper.emitted('update:settlement')?.at(-1)).toEqual([
            'instant',
        ]);
    });

    it('shows a refusal about a single key under the list', () => {
        const wrapper = mountCard({
            paymentMethods: ['stripe'],
            errors: { 'paymentMethods.1': 'The selected method is invalid.' },
        });

        expect(wrapper.find('fieldset').text()).toContain(
            'The selected method is invalid.',
        );
    });

    it('keeps the methods editable when the terms are frozen', () => {
        const wrapper = mountCard({
            paymentMethods: ['stripe'],
            termsFrozen: true,
        });

        expect(
            wrapper.find('#type-settlement').attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.find('#type-payment-method-mollie').attributes('disabled'),
        ).toBeUndefined();
    });
});
