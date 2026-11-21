<script setup lang="ts">
import { ref } from 'vue';
import { useHoloTilt } from '@/composables/useHoloTilt';

/**
 * The ticket's card (#292 §4.5) and its holographic sheen (#824): the
 * `<article>` the bands sit in, plus one decorative layer on top that follows
 * the pointer or the tilt of the phone (`useHoloTilt`). A revoked ticket is a
 * dead one and gets no foil (`holo` false).
 *
 * The sheen is `aria-hidden`, takes no pointer events and is absolutely
 * positioned, so it neither shifts the layout nor reaches a screen reader. The
 * card is its own stacking context (`isolate`) and the scan code's box inside
 * `TicketHolderBand` is lifted above the layer (`z-30` over `z-20`): the QR and
 * its white quiet zone are never tinted, whatever the light does.
 *
 * The foil is the theme's own hue wheel (`--chart-*` and `--accent`, ADR-0008,
 * so it follows the brand and the scheme), laid over the card with a soft-light
 * blend at a per-scheme strength (`--holo-strength`). Under
 * `prefers-reduced-motion` nothing listens and the layer keeps the still,
 * fainter defaults below.
 */
const props = withDefaults(defineProps<{ holo?: boolean }>(), { holo: true });

const card = ref<HTMLElement | null>(null);

if (props.holo) {
    useHoloTilt(card);
}
</script>

<template>
    <article
        ref="card"
        class="ticket-card relative isolate overflow-hidden rounded-surfaces-hero edge-surfaces border-border bg-surface-raised shadow-surfaces"
    >
        <slot />
        <div v-if="props.holo" class="ticket-holo" aria-hidden="true" />
    </article>
</template>

<style scoped>
.ticket-card {
    --holo-strength: 0.28;
}

:global(.dark) .ticket-card {
    --holo-strength: 0.4;
}

.ticket-holo {
    position: absolute;
    inset: 0;
    z-index: 20;
    pointer-events: none;
    mix-blend-mode: soft-light;
    opacity: var(--holo-strength);
    background: linear-gradient(
        115deg,
        var(--chart-1),
        var(--chart-4),
        var(--chart-2),
        var(--accent),
        var(--chart-5),
        var(--chart-1)
    );
    background-size: 250% 250%;
    background-position: var(--holo-x, 50%) var(--holo-y, 35%);
}

/* The glare under the light: strongest where the pointer is, gone at rest. */
.ticket-holo::after {
    content: '';
    position: absolute;
    inset: 0;
    opacity: var(--holo-a, 0.35);
    background: radial-gradient(
        circle at var(--holo-x, 50%) var(--holo-y, 35%),
        var(--on-scrim),
        transparent 45%
    );
}

@media (prefers-reduced-motion: reduce) {
    .ticket-holo {
        opacity: calc(var(--holo-strength) * 0.6);
    }
}
</style>
