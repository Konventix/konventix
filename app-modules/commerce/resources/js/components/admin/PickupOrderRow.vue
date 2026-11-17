<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { UserCheck, UserX } from '@lucide/vue';
import PersonName from '@/components/PersonName.vue';
import { Badge } from '@/components/ui/badge';
import { formatDateTime } from '@/lib/datetime';
import { pickupProgressLabel } from '../../lib/labels';

/**
 * One order in the pickups list: who, code, progress and what is to hand
 * over. A link to the order's own view; the page decides the href and which
 * row is the open one.
 */
defineProps<{
    order: Konventix.Commerce.Data.PickupOrderData;
    href: string;
    selected: boolean;
}>();

const progressClass: Record<string, string> = {
    paid: 'bg-warning/15 text-warning-contrast',
    prepared: 'bg-accent/15 text-accent',
    partial: 'bg-warning/15 text-warning-contrast',
    done: 'bg-success/15 text-success',
};

function summary(order: Konventix.Commerce.Data.PickupOrderData): string {
    return order.lines
        .map((line) => `${line.quantity}× ${line.label}`)
        .join(', ');
}
</script>

<template>
    <Link
        :href="href"
        preserve-scroll
        preserve-state
        class="flex min-h-16 flex-col gap-1 rounded-lg border border-border bg-surface p-3 hover:bg-subtle focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
        :class="selected ? 'border-accent ring-2 ring-accent/40' : ''"
        :aria-current="selected ? 'true' : undefined"
        :data-test="`order-${order.orderId}`"
    >
        <span class="flex flex-wrap items-center justify-between gap-2">
            <span class="min-w-0 font-medium break-words text-text">
                <PersonName
                    :name="order.buyerName"
                    :username="order.buyerUsername"
                    :fallback="order.orderReference"
                />
            </span>
            <Badge variant="outline" :class="progressClass[order.progress]">
                {{ pickupProgressLabel(order.progress) }}
            </Badge>
        </span>
        <span
            class="flex flex-wrap items-center gap-x-2 text-sm text-text-muted"
        >
            <span class="font-mono">{{ order.pickupCode }}</span>
            <span class="font-mono">{{ order.orderReference }}</span>
            <span
                v-if="order.ticketCheckedIn !== null"
                class="inline-flex items-center gap-1"
            >
                <UserCheck
                    v-if="order.ticketCheckedIn"
                    class="size-4"
                    aria-hidden="true"
                />
                <UserX v-else class="size-4" aria-hidden="true" />
                {{
                    order.ticketCheckedIn
                        ? $t('Checked in')
                        : $t('Not checked in')
                }}
            </span>
            <span v-if="order.paidAt">{{ formatDateTime(order.paidAt) }}</span>
        </span>
        <span class="text-sm break-words text-text-muted">{{
            summary(order)
        }}</span>
    </Link>
</template>
