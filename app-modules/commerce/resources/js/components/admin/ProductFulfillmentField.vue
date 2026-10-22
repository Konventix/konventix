<script setup lang="ts">
import { AlertCircle } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useFormField } from '@/composables/useFormField';
import { fulfillmentTypeLabel } from '../../lib/labels';

/**
 * The product editor's fulfillment field (F5b, D-COM-21, D-COM-25, D-COM-28,
 * ADR-0087): the type, `shipping` offered but disabled ("soon"), and what the
 * chosen type means for the product — for pickup at the event the chosen
 * event's pickup point, or why the product cannot be bought (no event, no
 * pickup point, several); for pickup at the organiser the operator's address.
 */
const props = defineProps<{
    modelValue: Konventix.Commerce.Enums.FulfillmentType;
    eventId: string | null;
    fulfillmentTypes: {
        value: Konventix.Commerce.Enums.FulfillmentType;
        selectable: boolean;
    }[];
    pickupPoints: Konventix.Commerce.Data.PickupPointStatusData[];
    pickupAddress: string[];
    error?: string;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: Konventix.Commerce.Enums.FulfillmentType];
}>();

const field = useFormField('fulfillmentType', {
    scope: 'product',
    hint: true,
});

const value = computed({
    get: () => props.modelValue,
    set: (next: Konventix.Commerce.Enums.FulfillmentType) =>
        emit('update:modelValue', next),
});

const pickupPoint = computed(
    () =>
        props.pickupPoints.find((point) => point.eventId === props.eventId) ??
        null,
);
</script>

<template>
    <div class="grid gap-2">
        <Label :for="field.id">{{ $t('Fulfillment') }}</Label>
        <NativeSelect v-model="value" v-bind="field.inputAttrs(props.error)">
            <option
                v-for="type in props.fulfillmentTypes"
                :key="type.value"
                :value="type.value"
                :disabled="!type.selectable"
            >
                {{
                    type.selectable
                        ? fulfillmentTypeLabel(type.value)
                        : $t(':type (soon)', {
                              type: fulfillmentTypeLabel(type.value),
                          })
                }}
            </option>
        </NativeSelect>
        <p :id="field.hintId" class="text-xs text-text-muted">
            {{
                $t(
                    'Every order has one way of handing over: a cart refuses to mix products of different kinds, and tickets are always their own order.',
                )
            }}
        </p>
        <InputError :id="field.errorId" :message="props.error" />

        <template v-if="value === 'pickup_at_event'">
            <Alert v-if="props.eventId === null">
                <AlertCircle class="size-4" />
                <AlertDescription>
                    {{
                        $t(
                            'Choose the event above: the goods are collected at its pickup point, and only holders of a ticket to it can order them.',
                        )
                    }}
                </AlertDescription>
            </Alert>
            <p
                v-else-if="pickupPoint?.state === 'one'"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'Collected at “:name”. Only holders of a ticket to the event can order it.',
                        { name: pickupPoint.names[0] ?? '' },
                    )
                }}
            </p>
            <Alert v-else-if="pickupPoint?.state === 'several'">
                <AlertCircle class="size-4" />
                <AlertDescription>
                    {{
                        $t(
                            'This event has :count active pickup points (:names). Switch all but one off on its hall plan — until then this product cannot be bought.',
                            {
                                count: String(pickupPoint.names.length),
                                names: pickupPoint.names.join(', '),
                            },
                        )
                    }}
                </AlertDescription>
            </Alert>
            <Alert v-else>
                <AlertCircle class="size-4" />
                <AlertDescription>
                    {{
                        $t(
                            'This event has no pickup point yet. Place a station of the type “Pickup point” on its hall plan and publish the plan — until then this product cannot be bought.',
                        )
                    }}
                </AlertDescription>
            </Alert>
        </template>

        <template v-else-if="value === 'pickup'">
            <p
                v-if="props.pickupAddress.length > 0"
                class="text-sm text-text-muted"
            >
                {{ $t('Collected at the organiser’s address:') }}
                {{ props.pickupAddress.join(', ') }}
            </p>
            <Alert v-else>
                <AlertCircle class="size-4" />
                <AlertDescription>
                    {{
                        $t(
                            'The operator has no postal address yet, so the shop cannot say where to collect. Add it in the operator settings.',
                        )
                    }}
                </AlertDescription>
            </Alert>
        </template>
    </div>
</template>
