<script setup lang="ts">
import { computed } from 'vue';

/**
 * The one `<img>` for a picture that can be large (#653 AP2): the library's
 * width variants as `srcset` with the `sizes` the slot really has, so a phone
 * fetches a 640px file instead of the 1.8 MB original.
 *
 * - `priority` is for the hero or the first picture above the fold: it is
 *   fetched at `fetchpriority="high"` and never lazy, so the browser does not
 *   wait for scripts to discover it (it is a real element in the server
 *   HTML as soon as SSR is on) nor queue it behind other images. Every other
 *   picture is `loading="lazy"` with `decoding="async"`.
 * - `width` + `height` (or an `aspectRatio` such as `3 / 1`) reserve the box
 *   before the bytes arrive, against layout shift. A picture that fills a box
 *   the parent already sizes (`absolute inset-0`, an `aspect-*` wrapper) needs
 *   neither.
 * - `srcset` is null for an item without variants (small picture, old row,
 *   not yet backfilled): the plain `src`, the original, is the fallback.
 *
 * Classes fall through to the `<img>`.
 */
const props = withDefaults(
    defineProps<{
        src: string;
        alt: string;
        srcset?: string | null;
        /** Defaults to the full viewport width. */
        sizes?: string;
        width?: number;
        height?: number;
        /** CSS `aspect-ratio`, e.g. "3 / 1". */
        aspectRatio?: string;
        priority?: boolean;
    }>(),
    { srcset: null, sizes: '100vw', priority: false },
);

const style = computed(() =>
    props.aspectRatio ? { aspectRatio: props.aspectRatio } : undefined,
);
</script>

<template>
    <img
        :src="src"
        :srcset="srcset || undefined"
        :sizes="srcset ? sizes : undefined"
        :alt="alt"
        :width="width"
        :height="height"
        :style="style"
        :loading="priority ? 'eager' : 'lazy'"
        :fetchpriority="priority ? 'high' : undefined"
        :decoding="priority ? undefined : 'async'"
    />
</template>
