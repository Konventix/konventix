<script setup lang="ts">
import { computed } from 'vue';
import { highlightBoxes, ringRadiusMm } from './highlights';
import type { Bbox } from './transform';

/**
 * Rings around some places of a read-only plan (#815): the public seat plan
 * marks the seats of a match's players with them, the same ring the organiser's
 * plan view draws around the seats a desk points at (F3c) — accent, a
 * non-scaling stroke and a radius that never falls under 18 px on screen, so
 * one seat in a whole hall stays findable. Drawn in the scene's `#overlay` slot
 * in plan millimetres. Decorative for assistive technology (`aria-hidden`):
 * the block names the same seats in a line of text, so the mark is never the
 * only way to learn them (BFSG). Takes no pointer. Design tokens only.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;

const props = defineProps<{
    document: Document;
    placeIds: string[];
    pxPerUnit: number;
    zoom: number;
}>();

const rings = computed(() => highlightBoxes(props.document, props.placeIds));

function centreOf(box: Bbox): { cx: number; cy: number } {
    return { cx: (box.minX + box.maxX) / 2, cy: (box.minY + box.maxY) / 2 };
}
</script>

<template>
    <g class="pointer-events-none" aria-hidden="true">
        <circle
            v-for="ring in rings"
            :key="ring.id"
            :cx="centreOf(ring.box).cx"
            :cy="centreOf(ring.box).cy"
            :r="ringRadiusMm(ring.box, props.zoom, props.pxPerUnit)"
            class="fill-accent/20 stroke-accent"
            stroke-width="4"
            vector-effect="non-scaling-stroke"
            :data-highlight-ring="ring.id"
        />
    </g>
</template>
