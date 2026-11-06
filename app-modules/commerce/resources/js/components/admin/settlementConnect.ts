import { trans } from 'laravel-vue-i18n';
import type {
    BankTransferDetailsForm,
    OnSiteDetailsForm,
} from './DeferredProviderFields.vue';

export type Provider =
    'stripe' | 'mollie' | 'unzer' | 'bank_transfer' | 'on_site';
export type DeferredProvider = 'bank_transfer' | 'on_site';

// local-type: form state of the connect-a-provider form, shared by the page and SettlementConnectForm
export type ConnectFormFields = {
    brand_id: string;
    provider: Provider;
    checkout_label: string;
    statement_descriptor_suffix: string;
    api_key: string;
    private_key: string;
    bank: BankTransferDetailsForm;
    onSite: OnSiteDetailsForm;
};

export function providerLabel(provider: Provider): string {
    const labels: Record<Provider, string> = {
        stripe: 'Stripe',
        mollie: 'Mollie',
        unzer: 'Unzer',
        bank_transfer: trans('Bank transfer (prepayment)'),
        on_site: trans('Pay at the entrance'),
    };

    return labels[provider];
}

export function isDeferred(provider: Provider): provider is DeferredProvider {
    return provider === 'bank_transfer' || provider === 'on_site';
}
