<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    gallery: Konventix.Gallery.Data.GalleryHeaderData;
    images: Konventix.Gallery.Data.GalleryImagePageData;
    expanded: Konventix.Gallery.Data.ExpandedImageData | null;
    openGraph: Konventix.Gallery.Data.OpenGraphData | null;
}>();
</script>

<template>
    <Head :title="gallery.name" />
    <h1 class="text-2xl font-semibold text-text">{{ gallery.name }}</h1>
</template>
