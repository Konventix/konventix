<script setup lang="ts">
import { computed } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { INVOICE } from '../../lib/paymentMethods';
import type { PaymentMethodOption } from '../../lib/paymentMethods';

/**
 * The door phase, "Abendkasse" (#823): from its start on, new bookings of the
 * type pay a fee per unit on top of the price and see only the methods ticked
 * here. The start is a wall clock; the instant conversion stays with the
 * page's submit (#237), like the sales window's.
 *
 * Not a frozen term: it reaches the bookings made after the start and
 * reinterprets no registration that exists. The fee is net, like the price,
 * and rides in the cart line's label. Invoice is no door method — it settles
 * as an order of its own and cannot be how a cart line is paid; a type that is
 * paid by invoice only has no door methods to choose.
 */
const props = defineProps<{
    catalogue: PaymentMethodOption[];
    /** The type's own methods: invoice only leaves nothing to choose. */
    paymentMethods: string[];
    errors: Partial<Record<string, string>>;
}>();

const doorStartsAt = defineModel<string>('doorStartsAt', { required: true });
const doorFeeNet = defineModel<string | null>('doorFeeNet', {
    required: true,
});
const doorPaymentMethods = defineModel<string[]>('doorPaymentMethods', {
    required: true,
});

const accounts = computed(() =>
    props.catalogue.filter((option) => option.key !== INVOICE),
);

const invoiceOnly = computed(
    () =>
        props.paymentMethods.length === 1 &&
        props.paymentMethods[0] === INVOICE,
);

const methodsError = computed(
    () =>
        props.errors.doorPaymentMethods ??
        Object.entries(props.errors).find(([key]) =>
            key.startsWith('doorPaymentMethods.'),
        )?.[1],
);

function toggle(key: string, checked: boolean): void {
    const next = new Set(doorPaymentMethods.value);

    if (checked) {
        next.add(key);
    } else {
        next.delete(key);
    }

    doorPaymentMethods.value = accounts.value
        .map((option) => option.key)
        .filter((candidate) => next.has(candidate));
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Door sale') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'From this moment on, new bookings pay the fee and see only the payment methods ticked here. Bookings made before keep their price. Leave the start empty for no door sale.',
                    )
                }}
            </p>

            <DateTimeField
                id="type-door-starts-at"
                v-model="doorStartsAt"
                :label="$t('Door sale starts')"
                :hint="
                    $t(
                        'Must be before the sale ends. Before it, the offer announces the door fee.',
                    )
                "
                :error="errors.doorStartsAt"
            />

            <div class="grid gap-2">
                <Label for="type-door-fee">{{ $t('Door fee per unit') }}</Label>
                <Input
                    id="type-door-fee"
                    v-model="doorFeeNet"
                    inputmode="decimal"
                    :placeholder="'10.00'"
                    aria-describedby="type-door-fee-hint"
                />
                <p id="type-door-fee-hint" class="text-xs text-text-muted">
                    {{
                        $t(
                            'Net, added to the price per unit; the price display and the tax class of the type apply.',
                        )
                    }}
                </p>
                <InputError :message="errors.doorFeeNet" />
            </div>

            <fieldset
                v-if="!invoiceOnly"
                class="grid gap-2"
                aria-describedby="type-door-methods-hint"
            >
                <legend class="mb-1 text-sm font-medium">
                    {{ $t('Payment methods at the door') }}
                </legend>
                <p id="type-door-methods-hint" class="text-sm text-text-muted">
                    {{
                        $t(
                            'Nothing ticked keeps the methods of the type during the door sale.',
                        )
                    }}
                </p>
                <div
                    v-for="option in accounts"
                    :key="option.key"
                    class="flex items-start gap-2"
                >
                    <Checkbox
                        :id="`type-door-method-${option.key}`"
                        :model-value="doorPaymentMethods.includes(option.key)"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                toggle(option.key, value === true)
                        "
                    />
                    <Label :for="`type-door-method-${option.key}`">
                        {{ option.label }}
                    </Label>
                </div>
                <InputError :message="methodsError" />
            </fieldset>
        </CardContent>
    </Card>
</template>
