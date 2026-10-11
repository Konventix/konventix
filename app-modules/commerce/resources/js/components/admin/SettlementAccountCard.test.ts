// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

/**
 * After a bank-detail save the card shows what the server stored (the
 * normalised IBAN), not the raw input (#372).
 */
const stored = reactive({ iban: 'DE89370400440532013000' });

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn() },
    useForm: (initial: Record<string, unknown>) => {
        const form = reactive({
            ...structuredClone(initial),
            errors: {},
            processing: false,
            isDirty: false,
            transform: () => form,
            defaults: vi.fn(),
            put: (_url: string, options: { onSuccess?: () => void }) => {
                options.onSuccess?.();
            },
        });

        return form;
    },
}));
vi.mock('@/routes/admin/settlement-accounts', () => {
    const route = () => ({ url: '/x' });

    return { details: route, disconnect: route, label: route };
});
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => vi.fn() }));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));
vi.mock('@/lib/datetime', () => ({ formatCalendarDate: (v: string) => v }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import DeferredProviderFields from './DeferredProviderFields.vue';
import SettlementAccountCard from './SettlementAccountCard.vue';

describe('SettlementAccountCard', () => {
    it('re-seeds the bank form from the stored details after a save', async () => {
        const wrapper = mount(SettlementAccountCard, {
            props: {
                account: {
                    id: 'a1',
                    provider: 'bank_transfer',
                    label: null,
                    checkoutLabel: null,
                    statementDescriptorSuffix: null,
                    providerAccountId: null,
                    connectedAt: null,
                    offered: true,
                    details: {
                        accountHolder: 'Verein',
                        iban: stored.iban,
                        bic: '',
                        bankName: '',
                        paymentWindowDays: 7,
                    },
                },
                stripeSetup: { secretKeySet: true },
            } as never,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: {
                    DeferredProviderFields: {
                        name: 'DeferredProviderFields',
                        props: ['bank'],
                        template: '<input class="iban" :value="bank.iban" />',
                    },
                },
            },
        });

        const fields = wrapper.findComponent(DeferredProviderFields);
        await fields.vm.$emit('update:bank', {
            ...(fields.props('bank') as object),
            iban: 'de89 3704 0044 0532 0130 00',
        });
        expect(wrapper.find('.iban').element).toHaveProperty(
            'value',
            'de89 3704 0044 0532 0130 00',
        );

        await wrapper.findAll('form')[1].trigger('submit');

        expect(wrapper.find('.iban').element).toHaveProperty(
            'value',
            'DE89370400440532013000',
        );
    });
});
