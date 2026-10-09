<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { edit as editCoupon } from '@/routes/admin/coupons';
import { index as codesIndex } from '@/routes/admin/coupons/codes';
import { index as redemptionsIndex } from '@/routes/admin/coupons/redemptions';

/** The coupon's three pages as one strip (coupons spec §9): settings, codes, redemptions. */
const props = defineProps<{
    couponId: string;
    current: 'settings' | 'codes' | 'redemptions';
}>();

const tabs = computed(() => [
    {
        key: 'settings',
        label: trans('Settings'),
        href: editCoupon(props.couponId).url,
    },
    {
        key: 'codes',
        label: trans('Codes'),
        href: codesIndex(props.couponId).url,
    },
    {
        key: 'redemptions',
        label: trans('Redemptions'),
        href: redemptionsIndex(props.couponId).url,
    },
]);
</script>

<template>
    <nav
        class="flex gap-1 border-b border-border"
        :aria-label="$t('Coupon sections')"
    >
        <Link
            v-for="tab in tabs"
            :key="tab.key"
            :href="tab.href"
            :aria-current="tab.key === props.current ? 'page' : undefined"
            class="-mb-px border-b-2 px-3 py-2 text-sm"
            :class="
                tab.key === props.current
                    ? 'border-primary font-medium text-text'
                    : 'border-transparent text-text-muted hover:text-text'
            "
        >
            {{ tab.label }}
        </Link>
    </nav>
</template>
