<script setup lang="ts">
import { MapPin } from '@lucide/vue';
import { computed } from 'vue';

/**
 * How the goods reach the buyer (F5b, D-COM-21, D-COM-25, D-COM-28,
 * D-COM-29), in the buyer's words — on the product page, in the cart and on
 * the order page. Pickup at the event names the event's pickup point and
 * says the ticket rule and that goods not collected are forfeited; pickup at
 * the organiser names the operator's address. Nothing for an order without
 * goods to collect.
 *
 * `missing` (shop and cart only): the event has no pickup point, so the
 * goods cannot be bought yet — said in words, never by colour alone.
 */
const props = withDefaults(
    defineProps<{
        type: Konventix.Commerce.Enums.FulfillmentType;
        pickupPointName?: string | null;
        missing?: boolean;
        pickupAddress?: string[];
        /** `order`: the goods are bought; drop the "only for ticket holders" rule. */
        context?: 'shop' | 'order';
    }>(),
    {
        pickupPointName: null,
        missing: false,
        pickupAddress: () => [],
        context: 'shop',
    },
);

const shows = computed(
    () => props.type === 'pickup_at_event' || props.type === 'pickup',
);
</script>

<template>
    <div
        v-if="shows"
        class="flex items-start gap-2 text-sm"
        data-test="fulfillment-note"
    >
        <MapPin
            class="mt-0.5 size-4 shrink-0 text-text-muted"
            aria-hidden="true"
        />
        <div class="flex flex-col gap-1">
            <template v-if="props.type === 'pickup_at_event'">
                <p v-if="props.missing" class="font-medium text-danger">
                    {{
                        $t(
                            'Cannot be ordered yet: the event has no pickup point.',
                        )
                    }}
                </p>
                <p v-else-if="props.pickupPointName" class="text-text">
                    {{
                        $t('Collected at the event, at “:point”.', {
                            point: props.pickupPointName,
                        })
                    }}
                </p>
                <p v-else class="text-text">
                    {{ $t('Collected at the event.') }}
                </p>
                <p v-if="props.context === 'shop'" class="text-text-muted">
                    {{
                        $t(
                            'Only for holders of a ticket to the event in their own name. Ordered on its own, not together with tickets.',
                        )
                    }}
                </p>
                <p v-if="props.context === 'shop'" class="text-text-muted">
                    {{
                        $t(
                            'Bought your ticket but not assigned it to yourself yet? Do that under “My tickets” first.',
                        )
                    }}
                </p>
                <p class="text-text-muted">
                    {{
                        $t(
                            'Goods not collected by the end of the event are forfeited.',
                        )
                    }}
                </p>
            </template>
            <template v-else>
                <p v-if="props.pickupAddress.length > 0" class="text-text">
                    {{
                        $t('Collected at the organiser: :address.', {
                            address: props.pickupAddress.join(', '),
                        })
                    }}
                </p>
                <p v-else class="text-text">
                    {{
                        $t(
                            'Collected at the organiser, who will tell you where.',
                        )
                    }}
                </p>
                <p v-if="props.context === 'shop'" class="text-text-muted">
                    {{ $t('Ordered on its own, not together with tickets.') }}
                </p>
            </template>
        </div>
    </div>
</template>
