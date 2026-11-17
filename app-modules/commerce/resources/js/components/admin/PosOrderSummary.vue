<script setup lang="ts">
import PersonName from '@/components/PersonName.vue';

/**
 * Who owes an open order at the desk and which order it is: the buyer with
 * their username, the short reference, the address and the reversal marker
 * (#788). Split out of the desk page so the page stays under its line budget.
 */
defineProps<{ order: Konventix.Commerce.Data.PosOrderData }>();
</script>

<template>
    <div class="flex min-w-0 flex-col">
        <span class="font-medium break-words">
            <PersonName
                :name="order.buyerName"
                :username="order.buyerUsername"
                fallback="—"
            />
        </span>
        <span class="text-sm break-words text-text-muted">
            <span class="font-mono">{{ order.reference }}</span>
            <span v-if="order.email" class="break-all">
                · {{ order.email }}</span
            >
            <span v-if="order.reversed" class="text-warning">
                · {{ $t('Payment reversed') }}
            </span>
        </span>
    </div>
</template>
