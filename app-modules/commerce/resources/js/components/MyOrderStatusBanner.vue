<script setup lang="ts">
import { CheckCircle2, Clock3, RotateCcw, XCircle } from '@lucide/vue';
import { computed } from 'vue';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import AwaitingSettlementNotice from './AwaitingSettlementNotice.vue';

/**
 * The one banner at the top of "my order": paid, payment reversed, waiting
 * for a bank transfer or door payment (ADR-0071), waiting for the provider,
 * or the last attempt failed. It only displays what the order already says;
 * it never decides payment truth.
 */
const props = defineProps<{
    order: Konventix.Commerce.Data.MyOrderDetailData;
}>();

const paid = computed(() => props.order.status === 'paid');
const reversed = computed(() => props.order.status === 'payment_reversed');
// A deferred order waits for a person, not a provider (ADR-0071): it gets
// its own banner below, never "waiting for the provider".
const awaitingConfirmation = computed(
    () =>
        props.order.status === 'pending' &&
        props.order.paymentStatus === 'pending' &&
        props.order.awaitingSettlementVia === null,
);
const lastAttemptFailed = computed(
    () =>
        props.order.status === 'pending' &&
        (props.order.paymentStatus === 'failed' ||
            props.order.paymentStatus === 'expired'),
);
</script>

<template>
    <div
        v-if="paid"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-success"
    >
        <CheckCircle2 class="size-5" />
        <span v-if="props.order.paidAt">
            {{
                $t('Payment received — you are all set (:time).', {
                    time: formatDateTime(props.order.paidAt),
                })
            }}
        </span>
        <span v-else>{{ $t('Payment received — you are all set.') }}</span>
        <span v-if="props.order.paymentProviderLabel" class="text-sm">
            {{
                $t('Paid via :via', {
                    via: [
                        props.order.paymentProviderLabel,
                        props.order.paymentMethodLabel,
                        props.order.paymentReference,
                    ]
                        .filter((part) => part)
                        .join(' · '),
                })
            }}
        </span>
    </div>

    <div
        v-else-if="reversed"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
    >
        <RotateCcw class="size-5" />
        <span v-if="props.order.repayDueOn">
            {{ $t('Payment reversed — this amount is owed again until') }}
            <time :datetime="props.order.repayDueOn">{{
                formatCalendarDate(props.order.repayDueOn)
            }}</time
            >.
        </span>
        <span v-else>
            {{ $t('Payment reversed — this amount is owed again.') }}
        </span>
    </div>

    <AwaitingSettlementNotice
        v-else-if="props.order.awaitingSettlementVia"
        :via="props.order.awaitingSettlementVia"
        variant="banner"
        :overdue="props.order.settlementOverdue"
    />

    <div
        v-else-if="awaitingConfirmation"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-text-muted"
    >
        <Clock3 class="size-5" />
        <span>
            {{
                $t(
                    'Waiting for the payment confirmation from the provider. This page can safely be revisited later.',
                )
            }}
        </span>
    </div>

    <div
        v-else-if="lastAttemptFailed"
        role="status"
        class="flex items-center gap-3 rounded-surfaces-inset edge-surfaces border-border bg-surface p-4 text-danger"
    >
        <XCircle class="size-5" />
        <span>{{ $t('The last payment attempt did not go through.') }}</span>
    </div>
</template>
