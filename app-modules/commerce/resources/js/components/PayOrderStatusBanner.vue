<script setup lang="ts">
import { CheckCircle2, RotateCcw, XCircle } from '@lucide/vue';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * The one status line above the payment choice of a cart order: paid,
 * payment reversed (ADR-0057 point 4) or the last attempt failed. The ids
 * are what the choice list's `aria-describedby` points at, so they stay.
 */
defineProps<{
    paid: boolean;
    reversed: boolean;
    lastAttemptFailed: boolean;
    repayDueOn: string | null;
}>();
</script>

<template>
    <div
        v-if="paid"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-success"
    >
        <CheckCircle2 class="size-5" />
        <span>{{ $t('Payment received — you are all set.') }}</span>
    </div>

    <div
        v-else-if="reversed"
        id="pay-order-reversed-notice"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
    >
        <RotateCcw class="size-5" />
        <span v-if="repayDueOn">
            {{ $t('Payment reversed — this amount is owed again until') }}
            <time :datetime="repayDueOn">{{
                formatCalendarDate(repayDueOn)
            }}</time
            >.
        </span>
        <span v-else>
            {{ $t('Payment reversed — this amount is owed again.') }}
        </span>
    </div>

    <div
        v-else-if="lastAttemptFailed"
        id="pay-order-failed-notice"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
    >
        <XCircle class="size-5" />
        <span>{{ $t('The last payment attempt did not go through.') }}</span>
    </div>
</template>
