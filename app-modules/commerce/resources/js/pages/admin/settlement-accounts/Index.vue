<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import {
    bankTransfer as connectBankTransfer,
    mollie as connectMollie,
    onSite as connectOnSite,
    stripe as connectStripe,
    unzer as connectUnzer,
} from '@/routes/admin/settlement-accounts';
import type {
    BankTransferDetailsForm,
    OnSiteDetailsForm,
} from '../../../components/admin/DeferredProviderFields.vue';
import SettlementAccountCard from '../../../components/admin/SettlementAccountCard.vue';
import type {
    ConnectFormFields,
    Provider,
} from '../../../components/admin/settlementConnect';
import SettlementConnectForm from '../../../components/admin/SettlementConnectForm.vue';
import StripeAccountCard from '../../../components/admin/StripeAccountCard.vue';

/**
 * Where each brand's money goes (ADR-0007/ADR-0039/ADR-0046). A brand may
 * hold several live accounts at once — one per provider — and the payer
 * chooses which one settles their order at checkout; there is no longer a
 * single answer here. This lists every live account per brand with its
 * offered state and its own checkout label, and below the list, a form to
 * connect whichever providers the brand hasn't connected yet.
 */
const props = defineProps<{
    /** The console selection: its card comes first and is marked (D-SEL-01). */
    selectedBrandId: string | null;
    brands: Konventix.Commerce.Data.SettlementBrandCardData[];
    stripeSetup: Konventix.Commerce.Data.StripeSetupData;
    /**
     * Whatever other modules have to say about selling for these brands
     * (#222) — today Compliance's warning about a brand whose checkout
     * resolves no AGB and no Widerrufsbelehrung. This page never learns
     * what they are.
     */
    slots: Konventix.Commerce.Data.SlotContributionData[];
}>();

const connectingBrandId = ref<string | null>(null);

// A data function, not an object: Inertia adopts the submitted data as the
// form's defaults after every successful post, and the page keeps its state
// across the redirect, so an object form would make `reset()` in
// `beginConnect()` hand brand A's IBAN, keys and label to brand B's form.
// With a function, `reset()` re-resolves these blanks every time.
const form = useForm<ConnectFormFields>(() => ({
    // Overwritten by `transform()` on submit, but declared here so the key
    // exists on the form's type — the server validates `brand_id` and its
    // error had nowhere to land otherwise.
    brand_id: '',
    provider: 'stripe' as Provider,
    checkout_label: '',
    statement_descriptor_suffix: '',
    api_key: '',
    private_key: '',
    bank: {
        accountHolder: '',
        iban: '',
        bic: '',
        bankName: '',
        paymentWindowDays: 7,
    } as BankTransferDetailsForm,
    onSite: { instructions: '' } as OnSiteDetailsForm,
}));

useUnsavedChanges(() => form.isDirty);

function beginConnect(
    brand: Konventix.Commerce.Data.SettlementBrandCardData,
): void {
    connectingBrandId.value = brand.id;
    form.reset();
    form.clearErrors();
    form.provider = brand.connectableProviders[0] ?? 'stripe';
}

function submitConnect(): void {
    const brandId = connectingBrandId.value;

    if (brandId === null) {
        return;
    }

    const done = {
        preserveScroll: true,
        onSuccess: () => (connectingBrandId.value = null),
    };

    if (form.provider === 'stripe') {
        form.transform((data) => ({
            brand_id: brandId,
            checkout_label: data.checkout_label,
            statement_descriptor_suffix: data.statement_descriptor_suffix,
        })).post(connectStripe().url, done);
    } else if (form.provider === 'mollie') {
        form.transform((data) => ({
            brand_id: brandId,
            api_key: data.api_key,
        })).post(connectMollie().url, done);
    } else if (form.provider === 'unzer') {
        form.transform((data) => ({
            brand_id: brandId,
            private_key: data.private_key,
        })).post(connectUnzer().url, done);
    } else if (form.provider === 'bank_transfer') {
        form.transform((data) => ({
            brandId,
            checkoutLabel: data.checkout_label,
            ...data.bank,
        })).post(connectBankTransfer().url, done);
    } else {
        form.transform((data) => ({
            brandId,
            checkoutLabel: data.checkout_label,
            ...data.onSite,
        })).post(connectOnSite().url, done);
    }
}
</script>

<template>
    <Head :title="$t('Settlement accounts')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Settlement accounts')"
            :description="$t('Each brand’s own payment-provider connections')"
        />

        <template
            v-for="slot in props.slots"
            :key="`${slot.module}-${slot.component}`"
        >
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>

        <p class="max-w-2xl text-sm text-text-muted">
            {{
                $t(
                    'Money flows directly from the participant into the operator’s own provider account — the platform never holds funds. A brand may connect several providers at once; the payer picks which one settles their order at checkout. A brand with no connected account settles manually.',
                )
            }}
        </p>

        <!--
            ADR-0058: Stripe is one account for the whole instance, so its
            keys are set once, above the per-brand list rather than inside a
            brand's connect dialog.
        -->
        <StripeAccountCard :setup="props.stripeSetup" />

        <Card
            v-for="brand in props.brands"
            :key="brand.id"
            class="border-border bg-surface"
        >
            <CardHeader>
                <CardTitle>
                    {{ brand.name }}
                    <Badge
                        v-if="brand.id === props.selectedBrandId"
                        variant="outline"
                        class="ml-2"
                    >
                        {{ $t('Selected') }}
                    </Badge>
                </CardTitle>
            </CardHeader>

            <CardContent class="flex flex-col gap-4">
                <p
                    v-if="brand.takesNoPayment"
                    role="alert"
                    class="rounded-md border border-danger p-3 text-sm font-medium text-danger"
                >
                    {{
                        $t(
                            'Paid registrations and products cannot be checked out until bank transfer, on-site or an online provider is connected.',
                        )
                    }}
                </p>

                <p
                    v-if="brand.accounts.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'No connected account — this brand settles manually.',
                        )
                    }}
                </p>

                <SettlementAccountCard
                    v-for="account in brand.accounts"
                    :key="account.id"
                    :account="account"
                    :stripe-setup="props.stripeSetup"
                />

                <template v-if="brand.connectableProviders.length > 0">
                    <template v-if="connectingBrandId === brand.id">
                        <SettlementConnectForm
                            :connect-form="form"
                            :brand-id="brand.id"
                            :connectable-providers="brand.connectableProviders"
                            @submit="submitConnect"
                            @cancel="connectingBrandId = null"
                        />
                    </template>

                    <Button
                        v-else
                        class="self-start"
                        size="sm"
                        @click="beginConnect(brand)"
                    >
                        {{ $t('Connect a provider') }}
                    </Button>
                </template>
            </CardContent>
        </Card>
    </div>
</template>
