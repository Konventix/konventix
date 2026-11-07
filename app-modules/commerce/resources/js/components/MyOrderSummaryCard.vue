<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import { taxNote } from '@/lib/purchaseTexts';

/** The order's lines, coupons and totals on the buyer's own order page. */
const props = defineProps<{
    order: Konventix.Commerce.Data.MyOrderDetailData;
}>();
</script>

<template>
    <Card class="border-border bg-surface">
        <CardHeader>
            <CardTitle>{{ $t('Order summary') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-2 text-sm">
            <div
                v-for="(line, index) in props.order.lines"
                :key="index"
                class="flex items-start justify-between gap-3"
            >
                <span class="min-w-0 break-words">
                    {{ line.quantity }}×
                    <Link
                        v-if="line.registrationUrl ?? line.productUrl"
                        :href="line.registrationUrl ?? line.productUrl ?? ''"
                        class="underline-offset-4 hover:underline"
                    >
                        {{ line.label }}
                    </Link>
                    <span v-else>{{ line.label }}</span>
                </span>
                <span class="shrink-0 tabular-nums">{{
                    formatMoney(
                        line.listGross ?? line.lineGross,
                        props.order.currency,
                    )
                }}</span>
            </div>
            <template v-if="props.order.coupons.length > 0">
                <div
                    class="mt-2 flex items-baseline justify-between gap-3 border-t border-border pt-2"
                >
                    <span>{{ $t('Subtotal') }}</span>
                    <span class="shrink-0 tabular-nums">{{
                        formatMoney(
                            props.order.subtotalGross ?? props.order.totalGross,
                            props.order.currency,
                        )
                    }}</span>
                </div>
                <div
                    v-for="coupon in props.order.coupons"
                    :key="coupon.code"
                    class="flex items-baseline justify-between gap-3 text-text-muted"
                >
                    <span class="min-w-0 break-all">{{
                        $t('Discount (:code)', { code: coupon.code })
                    }}</span>
                    <span class="shrink-0 tabular-nums">{{
                        '−' +
                        formatMoney(coupon.discountGross, props.order.currency)
                    }}</span>
                </div>
            </template>
            <div
                class="mt-2 flex items-baseline justify-between gap-3 border-t border-border pt-2 font-semibold"
            >
                <span>{{ $t('Total') }}</span>
                <span class="shrink-0 tabular-nums">{{
                    formatMoney(props.order.totalGross, props.order.currency)
                }}</span>
            </div>
            <p class="text-right text-xs text-text-muted">
                {{ taxNote('gross', props.order.smallBusinessScheme) }}
            </p>
            <p class="text-right text-xs text-text-muted">
                {{
                    $t(':net net, includes :tax tax', {
                        net: formatMoney(
                            props.order.totalNet,
                            props.order.currency,
                        ),
                        tax: formatMoney(
                            props.order.totalTax,
                            props.order.currency,
                        ),
                    })
                }}
            </p>
        </CardContent>
    </Card>
</template>
