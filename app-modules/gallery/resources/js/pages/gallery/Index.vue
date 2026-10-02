<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    galleries: Konventix.Gallery.Data.GalleryTileData[];
    nextPageUrl: string | null;
}>();
</script>

<template>
    <Head :title="$t('Gallery')" />
    <h1 class="text-2xl font-semibold text-text">{{ $t('Gallery') }}</h1>
</template>
