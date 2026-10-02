<script setup lang="ts">
import { useId } from 'vue';
import GalleryTile from './GalleryTile.vue';

/**
 * Gallery's contribution to Event's `event.landing.after` slot (spec §7):
 * the galleries of an ended event the visitor may see, as the index's
 * tiles. Nothing renders when the list is empty.
 */
const props = defineProps<{
    galleries: Konventix.Gallery.Data.GalleryTileData[];
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.galleries.length > 0"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-lg font-medium">
            {{ $t('Photos') }}
        </h2>

        <ul class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            <li v-for="tile in props.galleries" :key="tile.slug">
                <GalleryTile :tile="tile" />
            </li>
        </ul>
    </section>
</template>
