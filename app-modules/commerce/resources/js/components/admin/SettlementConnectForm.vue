<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import DeferredProviderFields from './DeferredProviderFields.vue';
import { isDeferred, providerLabel } from './settlementConnect';
import type { ConnectFormFields, Provider } from './settlementConnect';

/**
 * The connect-a-provider form of one brand's settlement card. It edits the
 * page's `useForm` object in place; the page owns which brand is being
 * connected and the submit (it differs per provider), so this only reports
 * `submit` and `cancel`.
 */
const props = defineProps<{
    connectForm: InertiaForm<ConnectFormFields>;
    brandId: string;
    connectableProviders: Provider[];
}>();

defineEmits<{ submit: []; cancel: [] }>();

// The form is the page's to mutate; this component only binds its fields.
const form = props.connectForm;

// The deferred routes validate camelCase Data objects (ADR-0009), so their
// errors arrive under keys the form does not declare.
const connectErrors = computed(
    () => form.errors as Partial<Record<string, string>>,
);
</script>

<template>
    <form
        class="flex max-w-md flex-col gap-4"
        @submit.prevent="$emit('submit')"
    >
        <!--
                                `brand_id` is set by `transform()` and never
                                typed, so its error belongs to the form rather
                                than to a field — announced, not silently
                                attached to nothing.
                            -->
        <p
            v-if="form.errors.brand_id || connectErrors.brandId"
            role="alert"
            class="rounded-md border border-danger p-3 text-sm font-medium text-danger"
        >
            {{ form.errors.brand_id ?? connectErrors.brandId }}
        </p>

        <div class="flex flex-col gap-2">
            <Label for="provider">{{ $t('Provider') }}</Label>
            <Select v-model="form.provider">
                <SelectTrigger
                    id="provider"
                    :aria-invalid="form.errors.provider ? true : undefined"
                    :aria-describedby="
                        form.errors.provider ? 'provider-error' : undefined
                    "
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="provider in props.connectableProviders"
                        :key="provider"
                        :value="provider"
                    >
                        {{ providerLabel(provider) }}
                    </SelectItem>
                </SelectContent>
            </Select>
            <InputError id="provider-error" :message="form.errors.provider" />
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
                    :placeholder="$t('Card, Apple Pay, Google Pay')"
                    :aria-invalid="
                        form.errors.checkout_label ? true : undefined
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
                    $t('Statement descriptor suffix (optional)')
                }}</Label>
                <Input
                    id="statement_descriptor_suffix"
                    v-model="form.statement_descriptor_suffix"
                    type="text"
                    maxlength="10"
                    autocomplete="off"
                    :placeholder="'SXLAN'"
                    :aria-invalid="
                        form.errors.statement_descriptor_suffix
                            ? true
                            : undefined
                    "
                    :aria-describedby="
                        form.errors.statement_descriptor_suffix
                            ? 'statement_descriptor_suffix-error'
                            : undefined
                    "
                />
                <InputError
                    id="statement_descriptor_suffix-error"
                    :message="form.errors.statement_descriptor_suffix"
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

        <div v-if="form.provider === 'mollie'" class="flex flex-col gap-2">
            <Label for="api_key">{{ $t('Mollie API key') }}</Label>
            <Input
                id="api_key"
                v-model="form.api_key"
                type="password"
                autocomplete="off"
                :aria-invalid="form.errors.api_key ? true : undefined"
                :aria-describedby="
                    form.errors.api_key ? 'api_key-error' : undefined
                "
            />
            <InputError id="api_key-error" :message="form.errors.api_key" />
        </div>

        <div v-if="form.provider === 'unzer'" class="flex flex-col gap-2">
            <Label for="private_key">{{ $t('Unzer private key') }}</Label>
            <Input
                id="private_key"
                v-model="form.private_key"
                type="password"
                autocomplete="off"
                :aria-invalid="form.errors.private_key ? true : undefined"
                :aria-describedby="
                    form.errors.private_key ? 'private_key-error' : undefined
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
                    :placeholder="providerLabel(form.provider)"
                    :aria-invalid="
                        connectErrors.checkoutLabel ? true : undefined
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
                :id-prefix="`connect-${props.brandId}`"
                :errors="connectErrors"
            />
        </template>

        <div class="flex items-center gap-3">
            <Button type="submit" :disabled="form.processing">{{
                form.provider === 'stripe' ? $t('Enable Stripe') : $t('Connect')
            }}</Button>
            <Button type="button" variant="ghost" @click="$emit('cancel')">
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
