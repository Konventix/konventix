<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { settlementAxisLabel } from '../lib/labels';
import {
    allowsInvoice,
    defaultOptions,
    derivedSettlement,
    isUnconnectedAccount,
    keptDefault,
    settlementAxisOf,
    settlementForAxis,
    toggleMethod,
} from '../lib/paymentMethods';
import type {
    PaymentMethodOption,
    SettlementAxis,
} from '../lib/paymentMethods';

/**
 * How a type is paid (ADR-0091 points 1–3, D-REG-32): the settlement axis
 * as free / paid / external, and for "paid" the payment methods the type
 * allows, the one the checkout pre-selects and — once invoice is ticked —
 * the payment terms.
 *
 * The axis and the terms freeze with the rest of the terms once the type
 * has sold; the methods and the default do not (they are snapshotted on
 * every settlement request). A list that would move the type between
 * "invoice only" and a cart type is still refused then, and the server says
 * so on the list.
 *
 * The options come from Platform's `PaymentMethodCatalogue`, which Commerce
 * binds: a method the brand has not connected can be ticked and is offered
 * once the brand connects it.
 */
const props = defineProps<{
    axisOptions: string[];
    catalogue: PaymentMethodOption[];
    termsFrozen: boolean;
    errors: Partial<Record<string, string>>;
}>();

/** The wire value: `free`, `instant` (= paid) or `external`. */
const settlement = defineModel<string>('settlement', { required: true });
const paymentMethods = defineModel<string[]>('paymentMethods', {
    required: true,
});
const defaultPaymentMethod = defineModel<string | null>(
    'defaultPaymentMethod',
    { required: true },
);
const termsDays = defineModel<number>('termsDays', { required: true });

const axis = computed<SettlementAxis>({
    get: () => settlementAxisOf(settlement.value),
    set: (value) => {
        settlement.value = settlementForAxis(value);
    },
});

const paid = computed(() => axis.value === 'paid');

const resulting = computed(() =>
    derivedSettlement(axis.value, paymentMethods.value),
);

const choices = computed(() =>
    defaultOptions(paymentMethods.value, props.catalogue),
);

/** The list's own refusal, or the first one about a single key. */
const methodsError = computed(
    () =>
        props.errors.paymentMethods ??
        Object.entries(props.errors).find(([key]) =>
            key.startsWith('paymentMethods.'),
        )?.[1],
);

/**
 * The new list is kept in a local: under a parent's `v-model` the model ref
 * still reads the old list until the parent re-renders.
 */
function toggle(key: string, checked: boolean): void {
    const next = toggleMethod(
        paymentMethods.value,
        key,
        checked,
        props.catalogue,
    );

    paymentMethods.value = next;
    defaultPaymentMethod.value = keptDefault(
        defaultPaymentMethod.value,
        next,
        props.catalogue,
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Payment') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="type-settlement">{{ $t('Settlement') }}</Label>
                <NativeSelect
                    id="type-settlement"
                    v-model="axis"
                    :disabled="props.termsFrozen"
                    aria-describedby="type-settlement-hint"
                >
                    <option
                        v-for="value in props.axisOptions"
                        :key="value"
                        :value="value"
                    >
                        {{ settlementAxisLabel(value) }}
                    </option>
                </NativeSelect>
                <p id="type-settlement-hint" class="text-sm text-text-muted">
                    <template v-if="!paid">{{
                        $t(
                            'No order and no invoice: nobody pays through the platform.',
                        )
                    }}</template>
                    <template v-else-if="resulting === 'invoice'">{{
                        $t(
                            'Invoice only: the form asks for a billing address, and the order and its invoice are placed at once, due after the payment terms.',
                        )
                    }}</template>
                    <template v-else>{{
                        $t(
                            'The registration goes to the cart and is paid with one of the methods below.',
                        )
                    }}</template>
                </p>
                <InputError :message="props.errors.settlement" />
            </div>

            <fieldset
                v-if="paid"
                class="grid gap-2"
                aria-describedby="type-payment-methods-hint"
            >
                <legend class="mb-1 text-sm font-medium">
                    {{ $t('Payment methods') }}
                </legend>
                <p
                    id="type-payment-methods-hint"
                    class="text-sm text-text-muted"
                >
                    {{
                        $t(
                            'Nothing ticked means every method the brand offers, except invoice. Changes reach new checkouts only.',
                        )
                    }}
                </p>
                <div
                    v-for="option in props.catalogue"
                    :key="option.key"
                    class="flex items-start gap-2"
                >
                    <Checkbox
                        :id="`type-payment-method-${option.key}`"
                        :model-value="paymentMethods.includes(option.key)"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                toggle(option.key, value === true)
                        "
                    />
                    <Label
                        :for="`type-payment-method-${option.key}`"
                        class="flex flex-col items-start gap-0.5"
                    >
                        <span>{{ option.label }}</span>
                        <span
                            v-if="isUnconnectedAccount(option)"
                            class="text-xs font-normal text-text-muted"
                        >
                            {{
                                $t(
                                    'Not connected — offered once the brand connects it',
                                )
                            }}
                        </span>
                    </Label>
                </div>
                <InputError :message="methodsError" />
            </fieldset>

            <div v-if="paid" class="grid gap-2">
                <Label for="type-default-payment-method">{{
                    $t('Default payment method')
                }}</Label>
                <NativeSelect
                    id="type-default-payment-method"
                    v-model="defaultPaymentMethod"
                    aria-describedby="type-default-payment-method-hint"
                >
                    <option :value="null">
                        {{ $t('The brand’s default') }}
                    </option>
                    <option
                        v-for="option in choices"
                        :key="option.key"
                        :value="option.key"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
                <p
                    id="type-default-payment-method-hint"
                    class="text-xs text-text-muted"
                >
                    {{ $t('Ticked in advance at checkout.') }}
                </p>
                <InputError :message="props.errors.defaultPaymentMethod" />
            </div>

            <div
                v-if="paid && allowsInvoice(paymentMethods)"
                class="grid gap-2"
            >
                <Label for="type-terms">{{ $t('Payment terms') }}</Label>
                <Input
                    id="type-terms"
                    v-model.number="termsDays"
                    type="number"
                    min="0"
                    :disabled="props.termsFrozen"
                    aria-describedby="type-terms-hint"
                />
                <p id="type-terms-hint" class="text-xs text-text-muted">
                    {{ $t('Days until an invoice is due.') }}
                </p>
                <InputError :message="props.errors.termsDays" />
            </div>
        </CardContent>
    </Card>
</template>
