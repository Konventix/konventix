<script setup lang="ts">
import CountsTrendCard from '@/components/dashboard/CountsTrendCard.vue';

/**
 * Gallery's card in the console dashboard's community zone (step-5 §6):
 * images uploaded per bucket, per brand.
 * Registered by `GalleryServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/gallery/uploads`.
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
        :title="$t('Images uploaded')"
        :value-label="$t('Images uploaded')"
        :empty-text="$t('No images uploaded in this period.')"
    />
</template>
