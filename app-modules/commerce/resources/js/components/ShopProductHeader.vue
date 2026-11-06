<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { displayUnitAmount, taxNote } from '@/lib/purchaseTexts';
import AgeRestrictionBadge from './AgeRestrictionBadge.vue';
import FulfillmentNote from './FulfillmentNote.vue';

/**
 * The top of a shop product page: name, badges, description, price, the
 * youth-protection note, how the goods arrive and the pre-order deadline.
 * Display only — the variant picker and the buy button stay in the page.
 */
const props = defineProps<{
    product: Konventix.Commerce.Data.ShopProductData;
    currency: string;
    pickupAddress: string[];
}>();
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="flex flex-wrap items-center gap-3">
            <Heading as="h1" :title="props.product.name" />
            <AgeRestrictionBadge :restriction="props.product.ageRestriction" />
            <span
                v-if="props.product.soldOut"
                class="rounded-controls-pill edge-controls-flat bg-danger/15 px-2 py-0.5 text-xs font-medium text-danger shadow-controls-flat"
            >
                {{ $t('Sold out') }}
            </span>
        </div>

        <p v-if="props.product.description" class="max-w-prose text-text-muted">
            {{ props.product.description }}
        </p>

        <p class="text-lg font-medium text-text">
            {{ formatMoney(displayUnitAmount(props.product), props.currency) }}
            <span class="text-sm font-normal text-text-muted">
                {{
                    taxNote(
                        props.product.priceDisplay,
                        props.product.smallBusinessScheme,
                    )
                }}
            </span>
        </p>

        <p
            v-if="props.product.ageRestriction !== 'none'"
            class="text-sm text-text-muted"
            data-test="age-note"
        >
            {{
                $t(
                    'Youth protection: only for people aged :age or older. The goods are handed over to people of that age only.',
                    {
                        age: props.product.ageRestriction,
                    },
                )
            }}
        </p>

        <FulfillmentNote
            :type="props.product.fulfillmentType"
            :pickup-point-name="props.product.pickupPointName"
            :missing="props.product.pickupPointMissing"
            :pickup-address="props.pickupAddress"
        />

        <p
            v-if="props.product.preOrderDeadlineAt"
            class="text-sm"
            :class="
                props.product.preOrderClosed
                    ? 'font-medium text-danger'
                    : 'text-text-muted'
            "
            data-test="pre-order-deadline"
        >
            <template v-if="props.product.preOrderClosed">
                {{
                    $t('Pre-orders closed on :deadline.', {
                        deadline: formatDateTime(
                            props.product.preOrderDeadlineAt,
                        ),
                    })
                }}
            </template>
            <template v-else>
                {{
                    $t('Pre-order until :deadline.', {
                        deadline: formatDateTime(
                            props.product.preOrderDeadlineAt,
                        ),
                    })
                }}
            </template>
        </p>
    </div>
</template>
