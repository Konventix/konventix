<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Minus, Plus, Trash2 } from '@lucide/vue';
import { formatMoney } from '@/lib/money';
import { taxNote } from '@/lib/purchaseTexts';
import AgeRestrictionBadge from './AgeRestrictionBadge.vue';

/**
 * One line of the cart with its quantity stepper and remove button. The
 * page owns the requests: this row only shows the line and emits what the
 * buyer asked for (`changeQuantity` with the new quantity, `remove`).
 */
defineProps<{
    line: Konventix.Commerce.Data.CartLineData;
    currency: string;
    smallBusinessScheme: boolean;
    /** This line's request is in flight: its controls are disabled. */
    busy: boolean;
    /** The refusal tied to the stepper of the line that was changed (#180). */
    quantityDescribedBy: string | undefined;
}>();

defineEmits<{ changeQuantity: [quantity: number]; remove: [] }>();
</script>

<template>
    <li
        class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat sm:flex-row sm:items-center sm:justify-between"
        :class="line.kind === 'deposit' && 'ml-4 py-3'"
        :data-test="line.kind === 'deposit' ? 'cart-deposit-line' : 'cart-line'"
    >
        <div class="flex min-w-0 flex-1 flex-col gap-1">
            <Link
                v-if="line.url"
                :href="line.url"
                class="font-medium break-words text-text underline-offset-4 hover:underline"
            >
                {{ line.label }}
            </Link>
            <span v-else class="font-medium text-text">{{ line.label }}</span>
            <span
                v-if="line.ageRestriction && line.ageRestriction !== 'none'"
                class="flex flex-wrap items-center gap-2 text-sm text-text-muted"
            >
                <AgeRestrictionBadge :restriction="line.ageRestriction" />
                {{
                    $t(
                        'Youth protection: the goods are handed over to people of this age only.',
                    )
                }}
            </span>
            <span
                v-if="line.preOrderClosed"
                class="text-sm font-medium text-danger"
                role="alert"
                data-test="pre-order-closed"
            >
                {{
                    $t(
                        'The pre-order deadline for this item has passed. Remove it to continue.',
                    )
                }}
            </span>
            <span class="text-sm text-text-muted">
                {{
                    $t(':amount each', {
                        amount: formatMoney(line.unitAmountGross, currency),
                    })
                }}
                {{ taxNote('gross', smallBusinessScheme) }}
            </span>
        </div>

        <div class="flex items-center justify-between gap-3 sm:justify-end">
            <div v-if="line.canChangeQuantity" class="flex items-center gap-1">
                <button
                    type="button"
                    class="inline-flex size-9 items-center justify-center rounded-controls edge-controls border-border text-text-muted shadow-controls-flat transition hover:bg-surface-muted hover:text-text disabled:pointer-events-none disabled:opacity-50 sm:size-7"
                    :disabled="busy || line.quantity <= 1"
                    :aria-describedby="quantityDescribedBy"
                    :aria-label="
                        $t('Decrease quantity of :item', {
                            item: line.label,
                        })
                    "
                    @click="$emit('changeQuantity', line.quantity - 1)"
                >
                    <Minus class="size-3" />
                </button>
                <span
                    class="w-6 text-center text-sm tabular-nums"
                    aria-live="polite"
                >
                    {{ line.quantity }}
                </span>
                <button
                    type="button"
                    class="inline-flex size-9 items-center justify-center rounded-controls edge-controls border-border text-text-muted shadow-controls-flat transition hover:bg-surface-muted hover:text-text disabled:pointer-events-none disabled:opacity-50 sm:size-7"
                    :disabled="
                        busy ||
                        (line.maxQuantity !== null &&
                            line.quantity >= line.maxQuantity)
                    "
                    :aria-describedby="quantityDescribedBy"
                    :aria-label="
                        $t('Increase quantity of :item', {
                            item: line.label,
                        })
                    "
                    @click="$emit('changeQuantity', line.quantity + 1)"
                >
                    <Plus class="size-3" />
                </button>
            </div>
            <span v-else class="text-sm text-text-muted">
                {{
                    $t('Qty :quantity', {
                        quantity: String(line.quantity),
                    })
                }}
            </span>

            <span
                class="ml-auto shrink-0 text-right text-sm font-medium text-text tabular-nums sm:ml-0 sm:w-20"
            >
                {{ formatMoney(line.lineGross, currency) }}
            </span>

            <button
                v-if="line.kind !== 'deposit'"
                type="button"
                class="inline-flex size-9 shrink-0 items-center justify-center rounded-controls text-text-muted transition hover:bg-danger/10 hover:text-danger disabled:pointer-events-none disabled:opacity-50 sm:size-8"
                :disabled="busy"
                :aria-label="
                    $t('Remove :item from your cart', {
                        item: line.label,
                    })
                "
                @click="$emit('remove')"
            >
                <Trash2 class="size-4" />
            </button>
            <!-- Keeps the amounts of a deposit row in their column. -->
            <span
                v-else
                class="hidden size-8 shrink-0 sm:block"
                aria-hidden="true"
            />
        </div>
    </li>
</template>
