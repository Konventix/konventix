<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { taxTreatmentLabel } from '../../lib/labels';

/** The order's lines with their discounts, the total and how it was taxed and paid. */
defineProps<{
    order: Konventix.Commerce.Data.CommerceOrderDetailOrderData;
    lines: Konventix.Commerce.Data.OrderCreditLineData[];
}>();
</script>

<template>
    <Card class="min-w-0 xl:col-span-2">
        <CardHeader>
            <CardTitle>{{ $t('Lines') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>
                            {{ $t('Item') }}
                        </TableHead>
                        <TableHead align="right">
                            {{ $t('Qty') }}
                        </TableHead>
                        <TableHead align="right">
                            {{ $t('Unit net') }}
                        </TableHead>
                        <TableHead align="right">
                            {{ $t('Tax %') }}
                        </TableHead>
                        <TableHead align="right">
                            {{ $t('Gross') }}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <template v-for="line in lines" :key="line.id">
                        <TableRow>
                            <TableCell>{{ line.label }}</TableCell>
                            <TableCell align="right">
                                {{ line.quantity }}
                            </TableCell>
                            <TableCell align="right">
                                {{
                                    formatMoney(
                                        line.unitAmountNet,
                                        order.currency,
                                    )
                                }}
                            </TableCell>
                            <TableCell align="right">
                                {{ line.taxRate }}
                            </TableCell>
                            <TableCell align="right">
                                {{
                                    formatMoney(
                                        line.listGross ?? line.lineGross,
                                        order.currency,
                                    )
                                }}
                            </TableCell>
                        </TableRow>
                        <TableRow
                            v-for="discount in line.discounts"
                            :key="`${line.id}-${discount.code}`"
                            class="text-text-muted"
                        >
                            <TableCell colspan="4" class="pl-6">
                                −
                                {{
                                    $t('Discount (:code)', {
                                        code: discount.code,
                                    })
                                }}
                            </TableCell>
                            <TableCell align="right">
                                {{
                                    '−' +
                                    formatMoney(
                                        discount.discountGross,
                                        order.currency,
                                    )
                                }}
                            </TableCell>
                        </TableRow>
                    </template>
                </TableBody>
                <TableFooter>
                    <TableRow>
                        <TableCell colspan="3">
                            {{ $t('Total') }}
                        </TableCell>
                        <TableCell align="right" class="text-text-muted">
                            {{
                                $t('+ :amount tax', {
                                    amount: formatMoney(
                                        order.totalTax,
                                        order.currency,
                                    ),
                                })
                            }}
                        </TableCell>
                        <TableCell align="right">
                            {{ formatMoney(order.totalGross, order.currency) }}
                        </TableCell>
                    </TableRow>
                </TableFooter>
            </Table>
            <p class="mt-2 text-xs text-text-muted">
                {{
                    $t('Tax treatment: :treatment', {
                        treatment: taxTreatmentLabel(order.taxTreatment),
                    })
                }}
                <template v-if="order.paidAt">
                    ·
                    {{
                        $t('paid :time', {
                            time: formatDateTime(order.paidAt),
                        })
                    }}
                </template>
                <template v-if="order.provider">
                    ·
                    {{
                        $t('via :provider', {
                            provider: order.providerLabel ?? order.provider,
                        })
                    }}
                    <template v-if="order.methodLabel">
                        · {{ order.methodLabel }}
                    </template>
                </template>
            </p>
        </CardContent>
    </Card>
</template>
