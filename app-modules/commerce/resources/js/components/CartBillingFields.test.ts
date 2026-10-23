// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CartBillingFields from './CartBillingFields.vue';

/**
 * The billing block of step one (#4) and, since #619, of an invoice chosen
 * at checkout: the four address fields always, an organization and a VAT ID
 * only with the invoice, every error linked to its field (ADR-0055, #180).
 */
const mountFields = (props: Record<string, unknown> = {}) =>
    mount(CartBillingFields, {
        props: {
            addressLine: '',
            postalCode: '',
            city: '',
            countryCode: 'DE',
            errors: {},
            ...props,
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });

const inputIds = (wrapper: ReturnType<typeof mountFields>): string[] =>
    wrapper.findAll('input').map((input) => input.attributes('id') ?? '');

describe('CartBillingFields', () => {
    it('asks for the address the total needs, and nothing more', () => {
        const wrapper = mountFields();

        expect(wrapper.text()).toContain(
            'Orders over 250 € need a billing address on the invoice.',
        );
        expect(wrapper.findAll('input')).toHaveLength(4);
        expect(wrapper.text()).not.toContain('VAT ID (optional)');
    });

    it('says why an invoice needs the address, and adds the organization and the VAT ID', () => {
        const wrapper = mountFields({ invoice: true });

        expect(wrapper.text()).toContain(
            'Paying by invoice needs your full billing address; an organization and a VAT ID are optional.',
        );
        expect(wrapper.findAll('input')).toHaveLength(6);
        expect(wrapper.text()).toContain('Organization (optional)');
        expect(wrapper.text()).toContain('VAT ID (optional)');

        // Every input has a label that names it.
        for (const id of inputIds(wrapper)) {
            expect(wrapper.find(`label[for="${id}"]`).exists(), id).toBe(true);
        }
    });

    it('links a refused field to its message', () => {
        const message = 'Paying by invoice needs your full billing address.';
        const wrapper = mountFields({
            invoice: true,
            errors: { billingCity: message },
        });

        const city = wrapper
            .findAll('input')
            .find((input) =>
                (input.attributes('aria-describedby') ?? '').includes('error'),
            );

        expect(city?.attributes('aria-invalid')).toBe('true');
        expect(
            wrapper
                .find(`#${city?.attributes('aria-describedby') ?? 'none'}`)
                .text(),
        ).toBe(message);
    });

    it('hands the organization and the VAT ID back to the page', async () => {
        const wrapper = mountFields({ invoice: true });
        const inputs = wrapper.findAll('input');

        await inputs[0]?.setValue('SXLAN e.V.');
        await inputs[5]?.setValue('DE123456789');

        expect(wrapper.emitted('update:organizationName')).toEqual([
            ['SXLAN e.V.'],
        ]);
        expect(wrapper.emitted('update:vatId')).toEqual([['DE123456789']]);
    });
});
