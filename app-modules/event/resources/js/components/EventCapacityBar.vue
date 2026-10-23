<script setup lang="ts">
import { computed, useId } from 'vue';

/**
 * The capacity bar of the `event-hero` block (D-EVT-16, #623): the share of
 * seats taken as a progress bar with its visible label — "73% of seats
 * taken". The percentage is the server's (`EventHeroResolvedData`): rounded
 * down and capped at 100, so a full bar means sold out. It is the same figure
 * the `ticket-stats` block prints, from the same snapshot.
 *
 * The bar is a `progressbar` named by its visible label, with the value in
 * `aria-valuenow`; the drawing itself is `aria-hidden`. The fill is an SVG
 * `rect` whose width is the share in a 0..100 viewBox, so there is no inline
 * style (as in the ticket-stats bar) and every colour is a design token.
 * `overBanner` is the hero with a picture: the fixed dark scrim sits under
 * the text, so the bar draws in `on-scrim` like the text does, readable in
 * either theme; without a banner it is the plain card's chart colour on a
 * muted track.
 */
const props = defineProps<{
    percent: number;
    overBanner?: boolean;
}>();

const labelId = useId();

const share = computed(() =>
    Math.min(100, Math.max(0, Math.trunc(props.percent))),
);
</script>

<template>
    <div class="mt-4 flex flex-col gap-1.5" data-test="event-hero-capacity">
        <p
            :id="labelId"
            class="text-sm tabular-nums"
            :class="props.overBanner ? '' : 'text-text-muted'"
            data-test="event-hero-capacity-label"
        >
            {{ $t(':percent% of seats taken', { percent: String(share) }) }}
        </p>
        <div
            role="progressbar"
            :aria-labelledby="labelId"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-valuenow="share"
            class="h-2 w-full overflow-hidden rounded-controls-pill"
            data-test="event-hero-capacity-bar"
        >
            <svg
                class="block size-full"
                viewBox="0 0 100 2"
                preserveAspectRatio="none"
                aria-hidden="true"
                focusable="false"
            >
                <rect
                    width="100"
                    height="2"
                    :class="
                        props.overBanner
                            ? 'fill-on-scrim/30'
                            : 'fill-surface-muted'
                    "
                />
                <rect
                    :width="share"
                    height="2"
                    :class="props.overBanner ? 'fill-on-scrim' : 'fill-chart-1'"
                    :data-share="share"
                    data-test="event-hero-capacity-fill"
                />
            </svg>
        </div>
    </div>
</template>
