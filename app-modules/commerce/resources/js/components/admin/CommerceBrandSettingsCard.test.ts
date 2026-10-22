// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

/**
 * The brand's payment settings card (ADR-0091 point 3, D-COM-37): the default
 * payment method is picked from the providers the brand has connected, never
 * invoice; a saved default whose provider was disconnected is still shown,
 * as not connected, so it can be seen and changed; "no default" travels as
 * null.
 */
const put = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const form = reactive({
            ...structuredClone(initial),
            errors: {} as Record<string, string>,
            processing: false,
            isDirty: false,
            transform(callback: (data: Record<string, unknown>) => unknown) {
                form.sent = () => callback({ ...initial, ...form });

                return form;
            },
            sent: (() => ({})) as () => unknown,
            put(url: string, options: unknown) {
                put(url, form.sent(), options);
            },
        });

        return form;
    },
}));
vi.mock('@/routes/admin/brands/commerce-settings', () => ({
    update: (brand: string) => ({
        url: `/admin/brands/${brand}/commerce-settings`,
    }),
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));

import CommerceBrandSettingsCard from './CommerceBrandSettingsCard.vue';

type Method = Konventix.Platform.Data.PaymentMethodOptionData;

const methods: Method[] = [
    { key: 'stripe', label: 'Stripe', connected: false },
    { key: 'mollie', label: 'Mollie', connected: false },
    { key: 'unzer', label: 'Unzer', connected: false },
    {
        key: 'bank_transfer',
        label: 'Bank transfer (prepayment)',
        connected: true,
    },
    { key: 'on_site', label: 'On site', connected: true },
];

const mountCard = (defaultPaymentMethod: string | null) =>
    mount(CommerceBrandSettingsCard, {
        props: {
            brandId: 'b1',
            settings: { reversalRepaymentDays: 7, defaultPaymentMethod },
            paymentMethods: methods,
        } as never,
        global: {
            mocks: {
                $t: (key: string, replacements: Record<string, string> = {}) =>
                    Object.entries(replacements).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

const optionTexts = (wrapper: ReturnType<typeof mountCard>) =>
    wrapper.findAll('select option').map((option) => option.text());

describe('CommerceBrandSettingsCard', () => {
    it('lists the connected providers and "no default", and never invoice', () => {
        const wrapper = mountCard(null);

        expect(optionTexts(wrapper)).toEqual([
            'No default — the first method on offer',
            'Bank transfer (prepayment)',
            'On site',
        ]);
        expect(wrapper.find('select').element.value).toBe('');
    });

    it('shows a saved default whose provider was disconnected, marked as not connected', () => {
        const wrapper = mountCard('stripe');

        expect(optionTexts(wrapper)).toEqual([
            'No default — the first method on offer',
            'Stripe (not connected)',
            'Bank transfer (prepayment)',
            'On site',
        ]);
        expect(wrapper.find('select').element.value).toBe('stripe');
    });

    it('selects the saved default', () => {
        expect(mountCard('on_site').find('select').element.value).toBe(
            'on_site',
        );
    });

    it('labels the select and ties its hint to it', () => {
        const wrapper = mountCard(null);
        const select = wrapper.find('select');

        expect(
            wrapper.find(`label[for="${select.attributes('id')}"]`).text(),
        ).toBe('Default payment method');
        expect(select.attributes('aria-describedby')).toContain(
            wrapper.find('p[id$="-hint"]').attributes('id'),
        );
    });

    it('sends the picked provider, and null for "no default"', async () => {
        const wrapper = mountCard('on_site');

        await wrapper.find('form').trigger('submit');
        expect(put.mock.calls.at(-1)?.[1]).toMatchObject({
            defaultPaymentMethod: 'on_site',
            reversalRepaymentDays: 7,
        });

        await wrapper.find('select').setValue('');
        await wrapper.find('form').trigger('submit');
        expect(put.mock.calls.at(-1)?.[1]).toMatchObject({
            defaultPaymentMethod: null,
        });
        expect(put.mock.calls.at(-1)?.[0]).toBe(
            '/admin/brands/b1/commerce-settings',
        );
    });
});
