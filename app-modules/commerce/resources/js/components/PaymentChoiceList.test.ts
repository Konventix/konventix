// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaymentChoiceList from './PaymentChoiceList.vue';

/**
 * Step one of the checkout (ADR-0091 point 3, D-COM-37, ADR-0055): one
 * choice list with the default ticked and one Continue. The pins are the
 * ones the law cares about — a group with a legend, native radios (arrows
 * and the space bar are the browser's), a word beside every icon, the state
 * not carried by colour alone — and the ones the checkout cares about: the
 * default starts ticked, Continue sends the ticked account, nothing is sent
 * while it is blocked.
 */
type Account = Konventix.Commerce.Data.CheckoutAccountData;

const stripe: Account = { id: 'acc-stripe', provider: 'stripe', label: 'Card' };
const transfer: Account = {
    id: 'acc-transfer',
    provider: 'bank_transfer',
    label: 'Bank transfer (prepayment)',
};
const door: Account = { id: 'acc-door', provider: 'on_site', label: 'On site' };

const interpolate = (
    key: string,
    replacements: Record<string, string> = {},
): string =>
    Object.entries(replacements).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );

const mountList = (props: Record<string, unknown>) =>
    mount(PaymentChoiceList, {
        props: {
            accounts: [stripe, transfer, door],
            defaultChoice: transfer.id,
            continueLabel: 'Continue',
            ...props,
        } as never,
        global: { mocks: { $t: interpolate } },
    });

const radios = (wrapper: ReturnType<typeof mountList>) =>
    wrapper.findAll<HTMLInputElement>('input[type="radio"]');

describe('PaymentChoiceList', () => {
    it('is a group with a legend and one native radio per method, sharing a name', () => {
        const wrapper = mountList({});

        expect(wrapper.find('fieldset > legend').text()).toBe(
            'How do you want to pay?',
        );
        expect(radios(wrapper)).toHaveLength(3);
        // One name makes it one group: the arrow keys move and select inside
        // it, the space bar selects, Tab leaves for Continue — natively.
        expect(
            new Set(radios(wrapper).map((r) => r.attributes('name'))).size,
        ).toBe(1);
        expect(wrapper.findAll('button')).toHaveLength(1);
    });

    it('ticks the default in advance and no other', () => {
        const wrapper = mountList({});

        expect(radios(wrapper).map((r) => r.element.checked)).toEqual([
            false,
            true,
            false,
        ]);
    });

    it('ticks the first method when the default is not in the list', () => {
        const wrapper = mountList({ defaultChoice: 'gone' });

        expect(radios(wrapper).map((r) => r.element.checked)).toEqual([
            true,
            false,
            false,
        ]);
    });

    it('names every method in words beside an icon that is hidden from assistive technology', () => {
        const wrapper = mountList({});
        const options = wrapper.findAll('[data-test="payment-choice-option"]');

        expect(options.map((o) => o.text())).toEqual([
            'Card',
            'Bank transfer (prepayment)',
            'On site',
        ]);

        for (const option of options) {
            expect(option.find('svg').attributes('aria-hidden')).toBe('true');
        }
    });

    it('marks the ticked row, so its stronger border follows the filled radio', async () => {
        const wrapper = mountList({});
        const options = () =>
            wrapper.findAll('[data-test="payment-choice-option"]');

        expect(options().map((o) => o.attributes('data-checked'))).toEqual([
            undefined,
            'true',
            undefined,
        ]);

        await radios(wrapper)[2].setValue(true);

        expect(options().map((o) => o.attributes('data-checked'))).toEqual([
            undefined,
            undefined,
            'true',
        ]);
    });

    it('sends the default with one Continue, and the picked method after a change', async () => {
        const wrapper = mountList({});

        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('continue')).toEqual([[transfer.id]]);

        await radios(wrapper)[0].setValue(true);
        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('continue')).toEqual([
            [transfer.id],
            [stripe.id],
        ]);
    });

    it('sends nothing while it is blocked or a request is in flight', async () => {
        const blocked = mountList({ disabled: true });
        await blocked.find('form').trigger('submit');
        expect(blocked.emitted('continue')).toBeUndefined();
        expect(blocked.find('button').attributes('disabled')).toBeDefined();

        const busy = mountList({ busy: true });
        await busy.find('form').trigger('submit');
        expect(busy.emitted('continue')).toBeUndefined();
    });

    it('describes the group by the deadline and status, and each radio by the refusal', () => {
        const wrapper = mountList({
            describedBy: 'pay-hold-notice pay-agreement-notice',
            continueDescribedBy: 'account-error',
            memberAttrs: {
                'aria-invalid': 'true',
                'aria-describedby': 'account-error',
            },
        });

        expect(wrapper.find('fieldset').attributes('aria-describedby')).toBe(
            'pay-hold-notice pay-agreement-notice',
        );
        expect(wrapper.find('button').attributes('aria-describedby')).toBe(
            'account-error',
        );

        for (const radio of radios(wrapper)) {
            expect(radio.attributes('aria-invalid')).toBe('true');
            expect(radio.attributes('aria-describedby')).toBe('account-error');
        }
    });

    it('keeps the ticked method when a reload still offers it, and moves off one that is gone', async () => {
        const wrapper = mountList({});

        await radios(wrapper)[2].setValue(true);
        await wrapper.setProps({ accounts: [stripe, door] });
        expect(radios(wrapper).map((r) => r.element.checked)).toEqual([
            false,
            true,
        ]);

        await wrapper.setProps({ accounts: [stripe, transfer] });
        expect(radios(wrapper).map((r) => r.element.checked)).toEqual([
            false,
            true,
        ]);
    });

    describe('with one method on offer', () => {
        it('shows it as text beside Continue instead of a group of one', async () => {
            const wrapper = mountList({
                accounts: [stripe],
                defaultChoice: stripe.id,
                describedBy: 'cart-countdown-notice',
                continueDescribedBy: 'cart-fulfillment-problem',
            });

            expect(wrapper.find('fieldset').exists()).toBe(false);
            expect(radios(wrapper)).toHaveLength(0);
            expect(
                wrapper.find('[data-test="payment-choice-single"]').text(),
            ).toBe('Payment method: Card');
            // No group to describe: Continue carries the deadline too.
            expect(wrapper.find('button').attributes('aria-describedby')).toBe(
                'cart-countdown-notice cart-fulfillment-problem',
            );

            await wrapper.find('form').trigger('submit');
            expect(wrapper.emitted('continue')).toEqual([[stripe.id]]);
        });
    });

    describe('with the details a choice asks for (#619)', () => {
        const invoice: Account = {
            id: 'invoice',
            provider: 'invoice',
            label: 'Invoice (payable within 14 days)',
        };

        const mountWithDetails = (props: Record<string, unknown>) =>
            mount(PaymentChoiceList, {
                props: {
                    accounts: [stripe, invoice],
                    defaultChoice: stripe.id,
                    continueLabel: 'Continue',
                    ...props,
                } as never,
                slots: {
                    details: `<template #details="{ selected }"><p data-test="details">{{ selected }}</p></template>`,
                },
                global: { mocks: { $t: interpolate } },
            });

        it('hands the slot the ticked method, between the list and Continue', async () => {
            const wrapper = mountWithDetails({});

            expect(wrapper.find('[data-test="details"]').text()).toBe(
                stripe.id,
            );

            await radios(wrapper)[1]?.setValue(true);

            expect(wrapper.find('[data-test="details"]').text()).toBe(
                'invoice',
            );

            // Read in order: the radios, what the choice asks for, Continue.
            const html = wrapper.html();
            expect(html.indexOf('fieldset')).toBeLessThan(
                html.indexOf('data-test="details"'),
            );
            expect(html.indexOf('data-test="details"')).toBeLessThan(
                html.indexOf('data-test="payment-choice-continue"'),
            );

            await wrapper.find('form').trigger('submit');
            expect(wrapper.emitted('continue')).toEqual([['invoice']]);
        });

        it('stacks a single method, its details and Continue', () => {
            const wrapper = mountWithDetails({
                accounts: [invoice],
                defaultChoice: invoice.id,
            });

            expect(wrapper.find('[data-test="details"]').text()).toBe(
                'invoice',
            );
            expect(wrapper.find('form').classes()).not.toContain('sm:flex-row');
        });
    });

    it('cannot continue with an empty offer', async () => {
        const wrapper = mountList({ accounts: [], defaultChoice: null });

        expect(wrapper.find('button').attributes('disabled')).toBeDefined();
        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('continue')).toBeUndefined();
    });
});
