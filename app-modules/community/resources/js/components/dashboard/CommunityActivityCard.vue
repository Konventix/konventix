<script setup lang="ts">
import CountsTrendCard from '@/components/dashboard/CountsTrendCard.vue';

/**
 * Community's card in the console dashboard's community zone (step-5 §6, R72):
 * posts per bucket and the active members, per brand.
 * Registered by `CommunityServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/community/activity`.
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
        :title="$t('Posts')"
        :value-label="$t('Posts')"
        :extra-label="$t('Active members')"
        :empty-text="$t('No posts in this period.')"
    />
</template>
