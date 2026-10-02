<script setup lang="ts">
/**
 * The "Galleries" page block (#412): preview cards of the galleries
 * `GalleriesBlock::resolve()` let this viewer see. Renders nothing when there
 * are none (D-GAL-08).
 */
defineProps<{
    galleries: Konventix.Gallery.Data.Blocks.GalleryPreviewData[];
}>();
</script>

<template>
    <section v-if="galleries.length > 0" class="flex flex-col gap-6">
        <ul class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            <li
                v-for="gallery in galleries"
                :key="gallery.slug"
                class="flex flex-col gap-2"
            >
                <a
                    :href="gallery.url"
                    class="group flex flex-col gap-2 rounded-controls focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <div
                        class="aspect-video w-full overflow-hidden rounded-controls bg-surface-muted"
                    >
                        <img
                            v-if="gallery.coverUrl"
                            :src="gallery.coverUrl"
                            :alt="gallery.coverAlt"
                            loading="lazy"
                            decoding="async"
                            class="size-full object-cover transition-transform group-hover:scale-105"
                        />
                    </div>
                    <span class="font-medium text-text group-hover:underline">{{
                        gallery.name
                    }}</span>
                </a>
                <span
                    v-if="gallery.eventName"
                    class="text-sm text-text-muted"
                    >{{ gallery.eventName }}</span
                >
                <ul v-if="gallery.thumbs.length > 0" class="flex gap-1">
                    <li
                        v-for="(thumb, index) in gallery.thumbs"
                        :key="index"
                        class="aspect-square min-w-0 flex-1 overflow-hidden rounded-controls bg-surface-muted"
                    >
                        <img
                            :src="thumb.url"
                            :alt="thumb.alt"
                            loading="lazy"
                            decoding="async"
                            class="size-full object-cover"
                        />
                    </li>
                </ul>
            </li>
        </ul>
    </section>
</template>
