<script setup lang="ts">
import { Heart } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { columnsFor, rowEndIndex } from '../lib/gridRow';

/**
 * The dense square grid (spec §6): every tile is a button; the panel slot
 * is a full-width row inserted after the last tile of the opened image's
 * row. The column count is measured in the browser; the server renders six
 * until then, and the panel's position is the only thing that can differ.
 */
type Image = Konventix.Gallery.Data.GalleryImageData;

const TILE_PX = 120;
const GAP_PX = 4;

const props = defineProps<{
    images: Image[];
    expandedId: string | null;
}>();

const emit = defineEmits<{ open: [id: string] }>();

const list = ref<HTMLElement | null>(null);
const columns = ref(6);
let observer: ResizeObserver | null = null;

onMounted(() => {
    if (list.value === null) {
        return;
    }

    columns.value = columnsFor(list.value.clientWidth, TILE_PX, GAP_PX);
    observer = new ResizeObserver(([entry]) => {
        columns.value = columnsFor(entry.contentRect.width, TILE_PX, GAP_PX);
    });
    observer.observe(list.value);
});

onBeforeUnmount(() => observer?.disconnect());

const expandedIndex = computed(() =>
    props.expandedId === null
        ? -1
        : props.images.findIndex((image) => image.id === props.expandedId),
);

/** Where the panel row goes; -1 when the image is beyond what is loaded. */
const panelAfter = computed(() =>
    expandedIndex.value < 0
        ? -1
        : rowEndIndex(expandedIndex.value, columns.value, props.images.length),
);
</script>

<template>
    <div class="flex flex-col gap-1">
        <div v-if="expandedId !== null && expandedIndex < 0">
            <slot name="panel" />
        </div>

        <ul
            ref="list"
            class="grid gap-1"
            style="
                grid-template-columns: repeat(auto-fill, minmax(7.5rem, 1fr));
            "
        >
            <template v-for="(image, index) in images" :key="image.id">
                <li>
                    <button
                        :id="`thumb-${image.id}`"
                        type="button"
                        class="group relative block aspect-square w-full overflow-hidden rounded-controls bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        :class="
                            image.id === expandedId ? 'ring-2 ring-ring' : ''
                        "
                        :aria-label="
                            $t(':alt, :count likes', {
                                alt: image.alt,
                                count: String(image.likeCount),
                            })
                        "
                        :aria-expanded="
                            image.id === expandedId ? 'true' : 'false'
                        "
                        @click="emit('open', image.id)"
                    >
                        <img
                            :src="image.thumbUrl"
                            alt=""
                            loading="lazy"
                            decoding="async"
                            class="size-full object-cover"
                        />
                        <span
                            aria-hidden="true"
                            class="absolute right-1 bottom-1 inline-flex items-center gap-1 rounded-controls bg-surface/80 px-1.5 py-0.5 text-xs text-text"
                        >
                            <Heart class="size-3" />
                            {{ image.likeCount }}
                        </span>
                    </button>
                </li>
                <li v-if="index === panelAfter" class="col-span-full">
                    <slot name="panel" />
                </li>
            </template>
        </ul>
    </div>
</template>
