<script setup lang="ts">
import { computed } from 'vue';

/**
 * A single horizontal bar split into labelled parts of one whole, for the
 * organiser dashboard (#92): "checked in of issued", "booked / held / free".
 * Plain HTML/CSS, no chart dependency, no client-only API (SSR-safe).
 *
 * Props API:
 * - `segments`: ordered `{ label, value, color }`; `color` is a CSS colour
 *   (use the theme's `var(--chart-N)` tokens, which carry light and dark
 *   values). The last segment may be the "rest" (free / not yet in).
 * - `title`: accessible name of the whole bar ("Seats, Main hall").
 *
 * Accessibility: the bar is `role="img"` with a one-sentence summary and every
 * number is printed in the legend below it, so nothing is colour-only. A
 * segment is never drawn narrower than its share; zero-width ones are skipped
 * in the bar but stay in the legend. Two segments may share a label; the
 * keys carry the position.
 */
const props = defineProps<{
    segments: { label: string; value: number; color: string }[];
    title: string;
}>();

const total = computed(() =>
    props.segments.reduce((sum, segment) => sum + segment.value, 0),
);

const drawn = computed(() =>
    props.segments
        .map((segment, index) => ({
            ...segment,
            key: `${index}-${segment.label}`,
            width: total.value ? (segment.value / total.value) * 100 : 0,
        }))
        .filter((segment) => segment.value > 0),
);

const summary = computed(
    () =>
        `${props.title}: ` +
        props.segments
            .map((segment) => `${segment.label} ${segment.value}`)
            .join(', '),
);
</script>

<template>
    <div class="flex flex-col gap-2">
        <div
            role="img"
            :aria-label="summary"
            class="flex h-3 w-full overflow-hidden rounded-full bg-surface-muted"
        >
            <div
                v-for="segment in drawn"
                :key="segment.key"
                class="h-full"
                :style="{
                    width: `${segment.width}%`,
                    backgroundColor: segment.color,
                }"
                data-test="segment"
            />
        </div>
        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-muted">
            <li
                v-for="(segment, index) in segments"
                :key="`${index}-${segment.label}`"
                class="flex items-center gap-1.5"
            >
                <span
                    class="size-2 rounded-full"
                    :style="{ backgroundColor: segment.color }"
                    aria-hidden="true"
                />
                <span>{{ segment.label }}</span>
                <span class="font-medium text-text tabular-nums">{{
                    segment.value
                }}</span>
            </li>
        </ul>
    </div>
</template>
