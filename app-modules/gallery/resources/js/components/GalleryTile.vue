<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import ResponsiveImage from '@/components/ResponsiveImage.vue';
import { show } from '@/routes/gallery';

/** One gallery on the index: square cover, name, event, image count. */
defineProps<{ tile: Konventix.Gallery.Data.GalleryTileData }>();
</script>

<template>
    <Link
        :href="show({ slug: tile.slug }).url"
        class="group flex flex-col gap-2 rounded-controls focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
    >
        <div
            class="aspect-square w-full overflow-hidden rounded-controls bg-surface-muted"
        >
            <ResponsiveImage
                v-if="tile.coverUrl"
                :src="tile.coverUrl"
                :alt="tile.coverAlt"
                aspect-ratio="1 / 1"
                class="size-full object-cover transition-transform group-hover:scale-105"
            />
        </div>
        <div class="flex flex-col">
            <span class="font-medium text-text group-hover:underline">{{
                tile.name
            }}</span>
            <span v-if="tile.eventName" class="text-sm text-text-muted">{{
                tile.eventName
            }}</span>
            <span class="text-sm text-text-muted">{{
                $tChoice(
                    '{1} :count image|[2,*] :count images',
                    tile.imageCount,
                    { count: String(tile.imageCount) },
                )
            }}</span>
        </div>
    </Link>
</template>
