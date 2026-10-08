<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import {
    bankTransfer as connectBankTransfer,
    mollie as connectMollie,
    onSite as connectOnSite,
    stripe as connectStripe,
    unzer as connectUnzer,
} from '@/routes/admin/settlement-accounts';
import CommerceBrandSettingsCard from '../../../components/admin/CommerceBrandSettingsCard.vue';
import DeferredProviderFields from '../../../components/admin/DeferredProviderFields.vue';
import type {
    BankTransferDetailsForm,
    OnSiteDetailsForm,
} from '../../../components/admin/DeferredProviderFields.vue';
import SettlementAccountCard from '../../../components/admin/SettlementAccountCard.vue';
import type { SettlementAccount } from '../../../components/admin/SettlementAccountCard.vue';
import StripeAccountCard from '../../../components/admin/StripeAccountCard.vue';

/**
 * Where each brand's money goes (ADR-0007/ADR-0039/ADR-0046). A brand may
 * hold several live accounts at once — one per provider — and the payer
 * chooses which one settles their order at checkout; there is no longer a
 * single answer here. This lists every live account per brand with its
 * offered state and its own checkout label, and below the list, a form to
 * connect whichever providers the brand hasn't connected yet.
 */
type Provider = 'stripe' | 'mollie' | 'unzer' | 'bank_transfer' | 'on_site';
type DeferredProvider = 'bank_transfer' | 'on_site';

type Props = {
    /** The console selection: its card comes first and is marked (D-SEL-01). */
    selectedBrandId: string | null;
    brands: {
        id: string;
        name: string;
        accounts: SettlementAccount[];
        connectableProviders: Provider[];
        commerceSettings: Konventix.Commerce.Data.CommerceBrandSettingsData;
        takesNoPayment: boolean;
    }[];
    stripeSetup: Konventix.Commerce.Data.StripeSetupData;
    /**
     * Whatever other modules have to say about selling for these brands
     * (#222) — today Compliance's warning about a brand whose checkout
     * resolves no AGB and no Widerrufsbelehrung. This page never learns
     * what they are.
     */
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[];
};

function providerLabel(provider: Provider): string {
    const labels: Record<Provider, string> = {
        stripe: 'Stripe',
        mollie: 'Mollie',
        unzer: 'Unzer',
        bank_transfer: trans('Bank transfer (prepayment)'),
        on_site: trans('Pay at the entrance'),
    };

    return labels[provider];
}

function isDeferred(provider: Provider): provider is DeferredProvider {
    return provider === 'bank_transfer' || provider === 'on_site';
}

const props = defineProps<Props>();

const connectingBrandId = ref<string | null>(null);

// A data function, not an object: Inertia adopts the submitted data as the
// form's defaults after every successful post, and the page keeps its state
// across the redirect, so an object form would make `reset()` in
// `beginConnect()` hand brand A's IBAN, keys and label to brand B's form.
// With a function, `reset()` re-resolves these blanks every time.
const form = useForm(() => ({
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

// The deferred routes validate camelCase Data objects (ADR-0009), so their
// errors arrive under keys the form does not declare.
const connectErrors = computed(
    () => form.errors as Partial<Record<string, string>>,
);

function beginConnect(brand: Props['brands'][number]): void {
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
                        <form
                            class="flex max-w-md flex-col gap-4"
                            @submit.prevent="submitConnect"
                        >
                            <!--
                                `brand_id` is set by `transform()` and never
                                typed, so its error belongs to the form rather
                                than to a field — announced, not silently
                                attached to nothing.
                            -->
                            <p
                                v-if="
                                    form.errors.brand_id ||
                                    connectErrors.brandId
                                "
                                role="alert"
                                class="rounded-md border border-danger p-3 text-sm font-medium text-danger"
                            >
                                {{
                                    form.errors.brand_id ??
                                    connectErrors.brandId
                                }}
                            </p>

                            <div class="flex flex-col gap-2">
                                <Label for="provider">{{
                                    $t('Provider')
                                }}</Label>
                                <Select v-model="form.provider">
                                    <SelectTrigger
                                        id="provider"
                                        :aria-invalid="
                                            form.errors.provider
                                                ? true
                                                : undefined
                                        "
                                        :aria-describedby="
                                            form.errors.provider
                                                ? 'provider-error'
                                                : undefined
                                        "
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="provider in brand.connectableProviders"
                                            :key="provider"
                                            :value="provider"
                                        >
                                            {{ providerLabel(provider) }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError
                                    id="provider-error"
                                    :message="form.errors.provider"
                                />
                            </div>

                            <!--
                                ADR-0058 point 3: enabling Stripe for a
                                brand asks for nothing Stripe has to
                                confirm — only the words the payer sees.
                            -->
                            <template v-if="form.provider === 'stripe'">
                                <p class="text-sm text-text-muted">
                                    {{
                                        $t(
                                            'This brand will settle through the Stripe account set above — no separate account, no onboarding. Enable it and the button appears at checkout as soon as a key is configured.',
                                        )
                                    }}
                                </p>

                                <div class="flex flex-col gap-2">
                                    <Label for="checkout_label">{{
                                        $t('Checkout button label (optional)')
                                    }}</Label>
                                    <Input
                                        id="checkout_label"
                                        v-model="form.checkout_label"
                                        type="text"
                                        autocomplete="off"
                                        :placeholder="
                                            $t('Card, Apple Pay, Google Pay')
                                        "
                                        :aria-invalid="
                                            form.errors.checkout_label
                                                ? true
                                                : undefined
                                        "
                                        :aria-describedby="
                                            form.errors.checkout_label
                                                ? 'checkout_label-error'
                                                : undefined
                                        "
                                    />
                                    <InputError
                                        id="checkout_label-error"
                                        :message="form.errors.checkout_label"
                                    />
                                </div>

                                <div class="flex flex-col gap-2">
                                    <Label for="statement_descriptor_suffix">{{
                                        $t(
                                            'Statement descriptor suffix (optional)',
                                        )
                                    }}</Label>
                                    <Input
                                        id="statement_descriptor_suffix"
                                        v-model="
                                            form.statement_descriptor_suffix
                                        "
                                        type="text"
                                        maxlength="10"
                                        autocomplete="off"
                                        :placeholder="'SXLAN'"
                                        :aria-invalid="
                                            form.errors
                                                .statement_descriptor_suffix
                                                ? true
                                                : undefined
                                        "
                                        :aria-describedby="
                                            form.errors
                                                .statement_descriptor_suffix
                                                ? 'statement_descriptor_suffix-error'
                                                : undefined
                                        "
                                    />
                                    <InputError
                                        id="statement_descriptor_suffix-error"
                                        :message="
                                            form.errors
                                                .statement_descriptor_suffix
                                        "
                                    />
                                    <p class="text-xs text-text-muted">
                                        {{
                                            $t(
                                                'What the payer reads on their card statement, so it names this brand rather than the operator. Stripe prepends the account’s own prefix and caps the two together at 22 characters, refusing the payment if they overflow — so ten characters is what fits beside the longest prefix Stripe allows. Shorten the prefix in the Stripe dashboard if you need more room here.',
                                            )
                                        }}
                                    </p>
                                </div>
                            </template>

                            <div
                                v-if="form.provider === 'mollie'"
                                class="flex flex-col gap-2"
                            >
                                <Label for="api_key">{{
                                    $t('Mollie API key')
                                }}</Label>
                                <Input
                                    id="api_key"
                                    v-model="form.api_key"
                                    type="password"
                                    autocomplete="off"
                                    :aria-invalid="
                                        form.errors.api_key ? true : undefined
                                    "
                                    :aria-describedby="
                                        form.errors.api_key
                                            ? 'api_key-error'
                                            : undefined
                                    "
                                />
                                <InputError
                                    id="api_key-error"
                                    :message="form.errors.api_key"
                                />
                            </div>

                            <div
                                v-if="form.provider === 'unzer'"
                                class="flex flex-col gap-2"
                            >
                                <Label for="private_key">{{
                                    $t('Unzer private key')
                                }}</Label>
                                <Input
                                    id="private_key"
                                    v-model="form.private_key"
                                    type="password"
                                    autocomplete="off"
                                    :aria-invalid="
                                        form.errors.private_key
                                            ? true
                                            : undefined
                                    "
                                    :aria-describedby="
                                        form.errors.private_key
                                            ? 'private_key-error'
                                            : undefined
                                    "
                                />
                                <InputError
                                    id="private_key-error"
                                    :message="form.errors.private_key"
                                />
                            </div>

                            <template v-if="isDeferred(form.provider)">
                                <div class="flex flex-col gap-2">
                                    <Label for="deferred_checkout_label">{{
                                        $t('Checkout button label (optional)')
                                    }}</Label>
                                    <Input
                                        id="deferred_checkout_label"
                                        v-model="form.checkout_label"
                                        type="text"
                                        autocomplete="off"
                                        :placeholder="
                                            providerLabel(form.provider)
                                        "
                                        :aria-invalid="
                                            connectErrors.checkoutLabel
                                                ? true
                                                : undefined
                                        "
                                        :aria-describedby="
                                            connectErrors.checkoutLabel
                                                ? 'deferred_checkout_label-error'
                                                : undefined
                                        "
                                    />
                                    <InputError
                                        id="deferred_checkout_label-error"
                                        :message="connectErrors.checkoutLabel"
                                    />
                                </div>

                                <DeferredProviderFields
                                    v-model:bank="form.bank"
                                    v-model:on-site="form.onSite"
                                    :provider="form.provider"
                                    :id-prefix="`connect-${brand.id}`"
                                    :errors="connectErrors"
                                />
                            </template>

                            <div class="flex items-center gap-3">
                                <Button
                                    type="submit"
                                    :disabled="form.processing"
                                    >{{
                                        form.provider === 'stripe'
                                            ? $t('Enable Stripe')
                                            : $t('Connect')
                                    }}</Button
                                >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    @click="connectingBrandId = null"
                                >
                                    {{ $t('Cancel') }}
                                </Button>
                                <span
                                    v-if="form.isDirty"
                                    role="status"
                                    class="text-sm text-warning"
                                >
                                    {{ $t('Unsaved changes') }}
                                </span>
                            </div>
                        </form>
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

                <!--
                    ADR-0057 point 4: the repayment window for money that
                    left again through one of the accounts above.
                -->
                <hr class="border-border" />
                <CommerceBrandSettingsCard
                    :brand-id="brand.id"
                    :settings="brand.commerceSettings"
                />
            </CardContent>
        </Card>
    </div>
</template>
