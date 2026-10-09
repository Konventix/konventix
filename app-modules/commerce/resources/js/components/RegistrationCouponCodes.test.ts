// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

/**
 * The registration form's code block: a submission that refuses several
 * codes shows every refusal (#443), not only the first.
 */
vi.mock('@inertiajs/vue3', () => ({
    useHttp: () => ({ processing: false, post: vi.fn() }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/lib/datetime', () => ({
    formatDate: (value: string) => value,
}));

import RegistrationCouponCodes from './RegistrationCouponCodes.vue';

function mountField(errors: Record<string, string>) {
    return mount(RegistrationCouponCodes, {
        props: { mode: 'field', showField: true, errors },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('RegistrationCouponCodes', () => {
    it('shows every refused code from the submission, one line each', () => {
        const wrapper = mountField({
            'couponCodes.0': 'EARLY20: This code has been used up.',
            'couponCodes.1': 'OLD10: This code has expired.',
            quantity: 'Not related.',
        });

        const lines = wrapper
            .findAll('[data-test="registration-coupon-error"]')
            .map((line) => line.text());

        expect(lines).toEqual([
            'EARLY20: This code has been used up.',
            'OLD10: This code has expired.',
        ]);
    });

    it('shows a bare couponCodes error too', () => {
        const wrapper = mountField({
            couponCodes: 'These codes cannot be used here.',
        });

        expect(wrapper.text()).toContain('These codes cannot be used here.');
    });
});
