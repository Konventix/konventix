<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Landmark, Store } from '@lucide/vue';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * What an order waiting for a transfer or a door payment tells its payer
 * (ADR-0071, #358). One component for the three pages that said it by hand
 * (`pay/Show`, `pay/Order`, `commerce/my/Show`); the server decides
 * everything (`awaitingSettlementVia`, `settlementDueOn`,
 * `settlementOverdue`), this only words it.
 *
 * - `summary`: the compact status on the pay pages, with the link to the
 *   order page where the full instructions live (`orderUrl`).
 * - `banner`: the order page's own banner — overdue transfer, waiting
 *   transfer, or door payment; the instructions sit right below it.
 *
 * Nothing renders when `via` is null: a hosted payment has its own
 * "waiting for the provider" notice. Text wraps (`min-w-0`, `break-words`)
 * so a long date or translation cannot widen a 360 px screen.
 */
const props = withDefaults(
    defineProps<{
        via: string | null;
        variant: 'summary' | 'banner';
        dueOn?: string | null;
        overdue?: boolean;
        orderUrl?: string;
    }>(),
    { dueOn: null, overdue: false, orderUrl: undefined },
);
</script>

<template>
    <div
        v-if="props.via === 'bank_transfer' || props.via === 'on_site'"
        role="status"
        data-testid="awaiting-settlement-notice"
        class="flex min-w-0 flex-col gap-2 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 break-words"
        :class="[
            // The banner keeps the order page's own text size.
            props.variant === 'banner' ? '' : 'text-sm',
            props.variant === 'banner' && props.overdue
                ? 'text-warning'
                : 'text-text-muted',
        ]"
    >
        <template v-if="props.variant === 'summary'">
            <span
                v-if="props.via === 'bank_transfer'"
                class="flex min-w-0 items-center gap-2"
            >
                <Landmark class="size-4 shrink-0" />
                <span class="min-w-0">
                    {{ $t('Bank transfer (prepayment)') }}
                    <template v-if="props.dueOn">
                        — {{ $t('Pay by') }}
                        <time :datetime="props.dueOn">{{
                            formatCalendarDate(props.dueOn)
                        }}</time>
                    </template>
                </span>
            </span>
            <span v-else class="flex min-w-0 items-center gap-2">
                <Store class="size-4 shrink-0" />
                <span class="min-w-0">{{ $t('Pay at the entrance') }}</span>
            </span>
            <Link
                v-if="props.orderUrl"
                :href="props.orderUrl"
                class="text-text underline underline-offset-4"
            >
                {{ $t('See how to pay on your order page') }}
            </Link>
        </template>
        <span v-else class="flex min-w-0 items-center gap-3">
            <Landmark
                v-if="props.via === 'bank_transfer'"
                class="size-5 shrink-0"
            />
            <Store v-else class="size-5 shrink-0" />
            <span v-if="props.via === 'on_site'" class="min-w-0">{{
                $t(
                    'You pay at the entrance. Your order is held; your ticket is issued once you have paid at the desk.',
                )
            }}</span>
            <span v-else-if="props.overdue" class="min-w-0">{{
                $t(
                    'The payment deadline has passed and your transfer has not reached us yet. Please transfer the amount as soon as possible, using the details below.',
                )
            }}</span>
            <span v-else class="min-w-0">{{
                $t(
                    'Waiting for your bank transfer. Your order is held; your ticket follows once the transfer has reached us.',
                )
            }}</span>
        </span>
    </div>
</template>
