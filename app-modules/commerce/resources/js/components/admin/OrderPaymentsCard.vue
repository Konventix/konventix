<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { paymentStatusLabel } from '../../lib/labels';

/** Every payment attempt of the order; webhooks are the settlement truth (ADR-0039). */
defineProps<{
    payments: Konventix.Commerce.Data.CommerceOrderPaymentData[];
}>();

/** A payment's recorded failure reason; only the app's own codes get a label. */
function failureReasonLabel(reason: string): string {
    return reason === 'superseded'
        ? trans('Replaced by another way to pay')
        : reason;
}

/**
 * A reversed payment is not "some non-succeeded state" (ADR-0057's
 * consequences say the detail page must show it as what it is): the money
 * arrived and left again, which reads as loss, not as pending.
 */
function paymentVariant(
    status: string,
): 'default' | 'secondary' | 'destructive' {
    if (status === 'succeeded') {
        return 'default';
    }

    return status === 'failed' || status === 'reversed'
        ? 'destructive'
        : 'secondary';
}

/** The instant the "When" column shows: when money arrived, else when the attempt failed. */
function paymentInstant(
    payment: Konventix.Commerce.Data.CommerceOrderPaymentData,
): string | null {
    return payment.receivedAt ?? payment.failedAt;
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Payments') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <p v-if="payments.length === 0" class="text-sm text-text-muted">
                {{ $t('No payment attempts yet.') }}
            </p>
            <Table v-else>
                <TableHeader>
                    <TableRow>
                        <TableHead>
                            {{ $t('Provider') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Status') }}
                        </TableHead>
                        <TableHead align="right">
                            {{ $t('Amount') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Reference') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('When') }}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="payment in payments" :key="payment.id">
                        <TableCell>
                            {{ payment.providerLabel }}
                            <p
                                v-if="payment.methodLabel"
                                class="text-xs text-text-muted"
                            >
                                {{ payment.methodLabel }}
                                <template v-if="payment.reference">
                                    · {{ payment.reference }}
                                </template>
                            </p>
                        </TableCell>
                        <TableCell>
                            <Badge :variant="paymentVariant(payment.status)">
                                {{ paymentStatusLabel(payment.status) }}
                            </Badge>
                            <p
                                v-if="payment.failureReason"
                                class="mt-1 text-xs text-text-muted"
                            >
                                {{ failureReasonLabel(payment.failureReason) }}
                            </p>
                        </TableCell>
                        <TableCell align="right">
                            {{ formatMoney(payment.amount, payment.currency) }}
                        </TableCell>
                        <TableCell class="text-text-muted">
                            {{ payment.externalId ?? '—' }}
                        </TableCell>
                        <TableCell class="text-text-muted">
                            <time
                                v-if="paymentInstant(payment)"
                                :datetime="paymentInstant(payment)!"
                                >{{
                                    formatDateTime(paymentInstant(payment))
                                }}</time
                            >
                            <template v-else>—</template>
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </CardContent>
    </Card>
</template>
