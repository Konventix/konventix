<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/brands/commerce-settings';

/**
 * The brand's payment settings (ADR-0057 point 4, #434; ADR-0091 point 3,
 * D-COM-37): the default payment method the checkout ticks in advance, and
 * how long a payer has to put back reversed money before
 * `commerce:cancel-unpaid-reversals` cancels the order. A card on the brand
 * edit page, contributed through `BrandSettingsCard` and shown only to a
 * viewer who may save it.
 *
 * The default is picked from the providers the brand has connected — never
 * invoice, which a ticket type opts into. A type may override it, and a
 * method the lines of a cart do not allow is not ticked. Disconnecting the
 * account leaves the saved value in place; it is listed here as "not
 * connected" so it can be seen and changed, and the checkout ignores it until
 * the provider is connected again.
 *
 * Its own `useForm` and its own ADR-0038 dirty guard, exactly as
 * `WaitingRoomSettingsCard` owns its own beside the page's other cards.
 */
type Settings = Konventix.Commerce.Data.CommerceBrandSettingsData;
type Method = Konventix.Platform.Data.PaymentMethodOptionData;

const props = defineProps<{
    brandId: string;
    settings: Settings;
    /** The connectable providers with whether the brand offers each now. */
    paymentMethods: Method[];
}>();

const form = useForm({
    // '' is "no default" in the select; the wire value is null.
    defaultPaymentMethod: props.settings.defaultPaymentMethod ?? '',
    reversalRepaymentDays: props.settings.reversalRepaymentDays,
});

useUnsavedChanges(() => form.isDirty);

/**
 * The connected providers, plus the saved one when it is no longer
 * connected, so the select can show what is stored instead of silently
 * reading "no default".
 */
const options = computed(() =>
    props.paymentMethods.filter(
        (method) =>
            method.connected ||
            method.key === (props.settings.defaultPaymentMethod ?? null),
    ),
);

const methodId = `commerce-default-payment-method-${props.brandId}`;
const methodHintId = `${methodId}-hint`;
const methodErrorId = `${methodId}-error`;
const fieldId = `commerce-repayment-days-${props.brandId}`;
const fieldHintId = `${fieldId}-hint`;
const errorId = `${fieldId}-error`;

function submit(): void {
    form.transform((data) => ({
        ...data,
        defaultPaymentMethod: data.defaultPaymentMethod || null,
    })).put(update(props.brandId).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Payment') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid max-w-md gap-2">
                    <Label :for="methodId">{{
                        $t('Default payment method')
                    }}</Label>
                    <NativeSelect
                        :id="methodId"
                        v-model="form.defaultPaymentMethod"
                        :aria-invalid="
                            form.errors.defaultPaymentMethod ? true : undefined
                        "
                        :aria-describedby="
                            form.errors.defaultPaymentMethod
                                ? `${methodHintId} ${methodErrorId}`
                                : methodHintId
                        "
                    >
                        <option value="">
                            {{ $t('No default — the first method on offer') }}
                        </option>
                        <option
                            v-for="method in options"
                            :key="method.key"
                            :value="method.key"
                        >
                            {{
                                method.connected
                                    ? method.label
                                    : $t(':method (not connected)', {
                                          method: method.label,
                                      })
                            }}
                        </option>
                    </NativeSelect>
                    <p :id="methodHintId" class="text-sm text-text-muted">
                        {{
                            $t(
                                'Ticked in advance at checkout. A ticket type can set its own, and a method the items in the cart do not allow is never ticked. Invoice is chosen per ticket type, never as a default for the whole brand.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="methodErrorId"
                        :message="form.errors.defaultPaymentMethod"
                    />
                </div>

                <div class="grid max-w-xs gap-2">
                    <Label :for="fieldId">{{
                        $t('Repayment window (days)')
                    }}</Label>
                    <Input
                        :id="fieldId"
                        v-model.number="form.reversalRepaymentDays"
                        type="number"
                        min="1"
                        max="60"
                        :aria-invalid="
                            form.errors.reversalRepaymentDays ? true : undefined
                        "
                        :aria-describedby="
                            form.errors.reversalRepaymentDays
                                ? `${fieldHintId} ${errorId}`
                                : fieldHintId
                        "
                    />
                    <p :id="fieldHintId" class="text-sm text-text-muted">
                        {{
                            $t(
                                'How many days a payer has to put back money that was reversed — a returned direct debit or a lost chargeback — before the order is cancelled. An order whose admission was already used is never cancelled; it becomes an open receivable instead.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="errorId"
                        :message="form.errors.reversalRepaymentDays"
                    />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save payment settings') }}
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
        </CardContent>
    </Card>
</template>
