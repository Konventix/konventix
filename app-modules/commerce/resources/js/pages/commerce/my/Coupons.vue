<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { show as showCart } from '@/routes/commerce/cart';
import { myCouponCodeStatusLabel } from '../../../lib/labels';

/**
 * My account → Coupons (#440, coupons spec §6): the personal codes this
 * account holds on this brand, in the order `MyCouponsController` sends
 * them: usable, upcoming, used, expired. A code is applied in the cart
 * ("Available for you" there); this page says what the person holds, what
 * it is for and until when.
 */
type Coupon = Konventix.Commerce.Data.MyCouponData;

const props = defineProps<{ coupons: Coupon[] }>();

const statusTone: Record<string, string> = {
    usable: 'bg-success/15 text-success',
    upcoming: 'bg-warning/15 text-warning-contrast',
    used: 'bg-subtle text-text',
    switched_off: 'bg-subtle text-text-muted',
    expired: 'bg-subtle text-text-muted',
};

/** A day in the reader's own zone and the operator's format (#243). */
function formatDay(value: string): string {
    return formatDateTime(value, { dateStyle: 'medium', timeStyle: undefined });
}
</script>

<template>
    <Head :title="$t('My coupons')" />

    <div class="mx-auto w-full max-w-3xl px-4 py-6">
        <Heading
            as="h1"
            :title="$t('My coupons')"
            :description="
                $t('Discount codes issued to your account on this brand')
            "
        />

        <p v-if="props.coupons.length === 0" class="text-sm text-text-muted">
            {{ $t('You hold no coupons on this brand.') }}
        </p>

        <ul v-else class="flex flex-col gap-3">
            <li
                v-for="coupon in props.coupons"
                :key="coupon.id"
                class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat sm:flex-row sm:items-center"
            >
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <span class="font-mono font-medium break-all text-text">{{
                        coupon.code
                    }}</span>
                    <span class="text-sm text-text"
                        >{{ coupon.name }} · {{ coupon.summary }}</span
                    >
                    <span class="text-sm text-text-muted">
                        {{
                            coupon.appliesTo.length > 0
                                ? $t('For :targets', {
                                      targets: coupon.appliesTo.join(', '),
                                  })
                                : $t('For everything on this brand')
                        }}
                    </span>
                    <span class="text-sm text-text-muted">
                        <template v-if="coupon.status === 'upcoming'">{{
                            $t('Valid from :date', {
                                date: formatDay(coupon.validFrom),
                            })
                        }}</template>
                        <template v-else-if="coupon.validUntil">{{
                            $t('Valid until :date', {
                                date: formatDay(coupon.validUntil),
                            })
                        }}</template>
                        <template v-else>{{ $t('No end date') }}</template>
                    </span>
                    <span class="pt-1">
                        <span
                            class="rounded-controls-pill edge-controls-flat px-2 py-0.5 text-xs font-medium shadow-controls-flat"
                            :class="
                                statusTone[coupon.status] ??
                                'bg-subtle text-text'
                            "
                        >
                            {{ myCouponCodeStatusLabel(coupon.status) }}
                        </span>
                    </span>
                </div>

                <div
                    v-if="coupon.status === 'usable'"
                    class="flex shrink-0 items-center justify-end"
                >
                    <!-- A real link, keyboard-reachable (.ai/rules/js.md). -->
                    <Button as-child variant="outline" size="sm">
                        <Link :href="showCart().url">{{
                            $t('Go to cart')
                        }}</Link>
                    </Button>
                </div>
            </li>
        </ul>
    </div>
</template>
