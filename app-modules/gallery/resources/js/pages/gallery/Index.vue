<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import GalleryTile from '../../components/GalleryTile.vue';

/**
 * The galleries the viewer may see. "Load more" is a real link: Inertia
 * fetches only the next page's props and they are appended here.
 */
type Tile = Konventix.Gallery.Data.GalleryTileData;

const props = defineProps<{
    galleries: Tile[];
    nextPageUrl: string | null;
}>();

const tiles = ref<Tile[]>([...props.galleries]);

watch(
    () => props.galleries,
    (incoming) => {
        const known = new Set(tiles.value.map((tile) => tile.slug));
        tiles.value = [
            ...tiles.value,
            ...incoming.filter((tile) => !known.has(tile.slug)),
        ];
    },
);
</script>

<template>
    <Head :title="$t('Gallery')" />

    <div
        class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <h1 class="text-2xl font-semibold text-text">{{ $t('Gallery') }}</h1>

        <p v-if="tiles.length === 0" class="text-text-muted">
            {{ $t('No galleries yet.') }}
        </p>

        <ul v-else class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            <li v-for="tile in tiles" :key="tile.slug">
                <GalleryTile :tile="tile" />
            </li>
        </ul>

        <Link
            v-if="nextPageUrl"
            :href="nextPageUrl"
            :only="['galleries', 'nextPageUrl']"
            preserve-scroll
            preserve-state
            class="self-center rounded-controls edge-controls border-border px-4 py-2 text-sm text-text hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            {{ $t('Load more galleries') }}
        </Link>
    </div>
</template>
