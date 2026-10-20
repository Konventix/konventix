<script setup lang="ts">
import CountsTrendCard from '@/components/dashboard/CountsTrendCard.vue';

/**
 * Identity's card in the console dashboard's community zone (step-5 §6):
 * new brand members per bucket and the members in all, per brand.
 * Registered by `IdentityServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/identity/new-members`.
 */
withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);
</script>

<template>
    <CountsTrendCard
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :title="$t('New members')"
        :value-label="$t('New members')"
        :extra-label="$t('Members')"
        :empty-text="$t('Nobody new in this period.')"
    />
</template>
