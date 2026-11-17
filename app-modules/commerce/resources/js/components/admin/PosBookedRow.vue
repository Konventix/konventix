<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import PersonName from '@/components/PersonName.vue';
import { formatMoney } from '@/lib/money';
import { index as attendeesIndex } from '@/routes/admin/events/attendees';
import { checkIn as scannerIndex } from '@/routes/admin/events/entrance';

/**
 * One booked payment on the cash desk while its ticket confirms. The page
 * owns the polling that moves `state`; this row only shows it.
 */
defineProps<{
    order: Konventix.Commerce.Data.PosOrderData;
    state: 'confirming' | 'ready' | 'timeout' | 'error';
    tickets: string[];
    eventId: string;
}>();
</script>

<template>
    <div
        class="rounded-lg border border-border p-4"
        :data-test="`booked-${order.id}`"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="min-w-0 font-medium break-words">
                <PersonName
                    :name="order.buyerName"
                    :username="order.buyerUsername"
                    :fallback="order.reference"
                />
            </span>
            <span>{{ formatMoney(order.totalGross, order.currency) }}</span>
        </div>
        <p v-if="state === 'confirming'" class="mt-2 text-sm text-text-muted">
            {{ $t('Payment booked, confirming …') }}
        </p>
        <div
            v-else-if="state === 'ready'"
            class="mt-2 flex flex-wrap items-center gap-3 text-sm"
        >
            <span class="min-w-0 break-words text-success">{{
                $t('Ticket :reference', {
                    reference: tickets.join(', '),
                })
            }}</span>
            <Link :href="scannerIndex(eventId).url" class="underline">
                {{ $t('On to the scanner') }}
            </Link>
        </div>
        <p v-else class="mt-2 text-sm text-text-muted">
            {{
                state === 'error'
                    ? $t(
                          'The payment is booked, but the ticket status could not be checked. Look it up in the attendee list.',
                      )
                    : $t(
                          'The payment is booked, but the ticket is not here yet. Look it up in the attendee list.',
                      )
            }}
            <Link :href="attendeesIndex(eventId).url" class="underline">
                {{ $t('Attendees') }}
            </Link>
        </p>
    </div>
</template>
