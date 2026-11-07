<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { AlertCircle } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * The billing party of the order, and — where an invoice is still withheld
 * for want of a postal address — the retrofit form. The page owns the form
 * (its `useForm`, the unsaved-changes guard and the submit); this card gets
 * it by reference and only emits `submit`.
 */
const props = defineProps<{
    order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
    billingForm: InertiaForm<{
        organizationName: string | null;
        recipientName: string | null;
        addressLine: string | null;
        postalCode: string | null;
        city: string | null;
        countryCode: string;
        vatId: string | null;
    }>;
    showForm: boolean;
}>();

defineEmits<{ submit: [] }>();

// The form is the page's to submit; this card only binds its own fields.
const form = props.billingForm;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Billing address') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <template v-if="showForm">
                <Alert>
                    <AlertCircle class="size-4" />
                    <AlertTitle>{{ $t('Address needed') }}</AlertTitle>
                    <AlertDescription>
                        {{
                            $t(
                                'This order is over 250 € and has no billing address, so no invoice has been issued yet. Complete it below to produce the invoice.',
                            )
                        }}
                    </AlertDescription>
                </Alert>
                <form
                    class="flex flex-col gap-3"
                    @submit.prevent="$emit('submit')"
                >
                    <div class="grid gap-2">
                        <Label for="billing-recipient">{{
                            $t('Recipient or organization')
                        }}</Label>
                        <Input
                            id="billing-recipient"
                            v-model="form.recipientName"
                            :placeholder="$t('Recipient name')"
                            :aria-invalid="
                                form.errors.recipientName ? true : undefined
                            "
                        />
                        <Input
                            id="billing-organization"
                            v-model="form.organizationName"
                            :placeholder="$t('Organization (optional)')"
                        />
                        <InputError :message="form.errors.recipientName" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="billing-address-line">{{
                            $t('Street and number')
                        }}</Label>
                        <Input
                            id="billing-address-line"
                            v-model="form.addressLine"
                            :aria-invalid="
                                form.errors.addressLine ? true : undefined
                            "
                        />
                        <InputError :message="form.errors.addressLine" />
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div class="grid gap-2">
                            <Label for="billing-postal-code">{{
                                $t('Postal code')
                            }}</Label>
                            <Input
                                id="billing-postal-code"
                                v-model="form.postalCode"
                                :aria-invalid="
                                    form.errors.postalCode ? true : undefined
                                "
                            />
                            <InputError :message="form.errors.postalCode" />
                        </div>
                        <div class="col-span-2 grid gap-2">
                            <Label for="billing-city">{{ $t('City') }}</Label>
                            <Input
                                id="billing-city"
                                v-model="form.city"
                                :aria-invalid="
                                    form.errors.city ? true : undefined
                                "
                            />
                            <InputError :message="form.errors.city" />
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div class="grid gap-2">
                            <Label for="billing-country-code">{{
                                $t('Country code')
                            }}</Label>
                            <Input
                                id="billing-country-code"
                                v-model="form.countryCode"
                                maxlength="2"
                                class="uppercase"
                                :aria-invalid="
                                    form.errors.countryCode ? true : undefined
                                "
                            />
                            <InputError :message="form.errors.countryCode" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="billing-vat-id">{{
                                $t('VAT ID (optional)')
                            }}</Label>
                            <Input id="billing-vat-id" v-model="form.vatId" />
                            <InputError :message="form.errors.vatId" />
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Save billing address') }}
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
            <template v-else-if="order.billingParty">
                <p>
                    {{
                        order.billingParty.organizationName ??
                        order.billingParty.recipientName ??
                        '—'
                    }}
                </p>
                <p class="text-text-muted">
                    {{
                        [
                            order.billingParty.addressLine,
                            [
                                order.billingParty.postalCode,
                                order.billingParty.city,
                            ]
                                .filter(Boolean)
                                .join(' '),
                            order.billingParty.countryCode,
                        ]
                            .filter(Boolean)
                            .join(', ') || '—'
                    }}
                </p>
            </template>
            <p v-else class="text-text-muted">
                {{ $t('No billing party on this order.') }}
            </p>
        </CardContent>
    </Card>
</template>
