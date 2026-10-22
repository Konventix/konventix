// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import CartPaymentMethodsProblem from './CartPaymentMethodsProblem.vue';

/**
 * D-COM-38 (#618): the sentence a cart gets when its lines share no payment
 * method. The server words it; the component shows it as an alert.
 */
describe('CartPaymentMethodsProblem', () => {
    const message =
        'These items share no payment method, so they cannot be paid in one order: “Aussteller-Paket” (Invoice); “Getränke” (Stripe). Please check them out separately.';

    it('shows the server sentence as an alert, so a screen reader announces why there is no Continue', () => {
        const wrapper = mount(CartPaymentMethodsProblem, {
            props: { message },
        });

        const alert = wrapper.get('[role="alert"]');

        expect(alert.text()).toBe(message);
        expect(alert.attributes('data-test')).toBe('payment-methods-problem');
    });

    it('colours the sentence with semantic tokens only', () => {
        const wrapper = mount(CartPaymentMethodsProblem, {
            props: { message },
        });

        const classes = wrapper.get('[role="alert"]').classes();

        expect(classes).toContain('text-danger');
        expect(classes).toContain('bg-surface-raised');
        expect(
            classes.some((name) => /-(zinc|gray|red|slate)-/.test(name)),
        ).toBe(false);
    });

    it('wraps a long item list instead of widening the page', () => {
        const wrapper = mount(CartPaymentMethodsProblem, {
            props: { message: message.repeat(4) },
        });

        expect(wrapper.get('[role="alert"]').classes()).toContain(
            'break-words',
        );
    });
});
