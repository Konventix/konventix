<script setup lang="ts">
import { formatMoney } from '@/lib/money';
import { taxNote } from '@/lib/purchaseTexts';

/**
 * The cart's money block (coupons spec §11, "everywhere a buyer sees
 * money"): the subtotal at list price, one row per applied code, the total
 * and the tax it contains. The code rows add up to subtotal − total to the
 * cent (`CartPricing` gives the last coupon on a line the rounding rest).
 * Gross throughout — every cart line is gross-displayed (R8). No tax line
 * under §19: there is none (#244).
 */
defineProps<{
    subtotalGross: string;
    coupons: Konventix.Commerce.Data.CartCouponData[];
    totalTax: string;
    totalGross: string;
    currency: string;
    smallBusinessScheme: boolean;
}>();
</script>

<template>
    <div class="flex flex-col gap-1 border-t border-border pt-4">
        <div
            class="flex items-baseline justify-between gap-3 text-sm text-text-muted"
        >
            <span>{{ $t('Subtotal') }}</span>
            <span class="shrink-0 tabular-nums">{{
                formatMoney(subtotalGross, currency)
            }}</span>
        </div>
        <div
            v-for="coupon in coupons"
            :key="coupon.id"
            class="flex items-baseline justify-between gap-3 text-sm text-text-muted"
            data-test="cart-totals-coupon"
        >
            <span class="min-w-0 break-words">{{
                $t('Discount (:code)', { code: coupon.code })
            }}</span>
            <span class="shrink-0 tabular-nums">{{
                '−' + formatMoney(coupon.discountGross, currency)
            }}</span>
        </div>
        <div
            class="flex items-baseline justify-between gap-3 font-semibold text-text"
        >
            <span>{{ $t('Total') }}</span>
            <span class="shrink-0 tabular-nums">{{
                formatMoney(totalGross, currency)
            }}</span>
        </div>
        <p class="text-right text-xs text-text-muted">
            {{ taxNote('gross', smallBusinessScheme) }}
        </p>
        <p
            v-if="!smallBusinessScheme"
            class="text-right text-xs text-text-muted"
        >
            {{
                $t('includes :amount tax', {
                    amount: formatMoney(totalTax, currency),
                })
            }}
        </p>
    </div>
</template>
