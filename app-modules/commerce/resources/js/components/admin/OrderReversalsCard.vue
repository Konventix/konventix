<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCaption,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { reversalStatusLabel } from '../../lib/labels';
import type { OrderReversal } from '../../pages/admin/orders/reversals';
import { reversalKindLabel } from '../../pages/admin/orders/reversals';

/** ADR-0057 point 8: every row the order has, withdrawn ones included. */
defineProps<{ reversals: OrderReversal[] }>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Reversals') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Money that left again after it had settled. The sale stands and the invoice is unchanged; a final reversal revives the receivable until the deadline below.',
                    )
                }}
            </p>
            <Table>
                <TableCaption class="sr-only">
                    {{ $t('Reversals recorded against this order') }}
                </TableCaption>
                <TableHeader>
                    <TableRow>
                        <TableHead>
                            {{ $t('Kind') }}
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
                            {{ $t('Reason') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Owed again until') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('When') }}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="reversal in reversals" :key="reversal.id">
                        <TableCell>
                            {{ reversalKindLabel(reversal.kind) }}
                            <span class="text-xs text-text-muted">
                                · {{ reversal.provider }}
                            </span>
                        </TableCell>
                        <TableCell>
                            <Badge
                                :variant="
                                    reversal.status === 'final'
                                        ? 'destructive'
                                        : 'secondary'
                                "
                            >
                                {{ reversalStatusLabel(reversal.status) }}
                            </Badge>
                        </TableCell>
                        <TableCell align="right">
                            {{
                                formatMoney(reversal.amount, reversal.currency)
                            }}
                            <!-- ADR-0007: the provider's fee is the
                                 organizer's own cost, never a line on
                                 our invoice — and only Stripe
                                 disputes report one. -->
                            <p
                                v-if="reversal.feeAmount"
                                class="text-xs text-text-muted"
                            >
                                {{
                                    $t('+ :amount fee', {
                                        amount: formatMoney(
                                            reversal.feeAmount,
                                            reversal.currency,
                                        ),
                                    })
                                }}
                            </p>
                        </TableCell>
                        <TableCell class="font-mono text-xs text-text-muted">
                            {{ reversal.providerReference }}
                        </TableCell>
                        <TableCell class="text-text-muted">
                            {{ reversal.reasonCode ?? '—' }}
                        </TableCell>
                        <TableCell class="text-text-muted">
                            {{ formatCalendarDate(reversal.repayDueOn) || '—' }}
                        </TableCell>
                        <TableCell class="text-text-muted">
                            <time
                                :datetime="
                                    reversal.finalizedAt ?? reversal.occurredAt
                                "
                                >{{
                                    formatDateTime(
                                        reversal.finalizedAt ??
                                            reversal.occurredAt,
                                    )
                                }}</time
                            >
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </CardContent>
    </Card>
</template>
