<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { useHoloTilt } from '@/composables/useHoloTilt';
import { GLITTER_MASK, loadLogoMark, overprintMask } from './holoSticker';
import type { LogoMark } from './holoSticker';

/**
 * The web ticket as a holographic sticker (#824): the card is an isolated
 * stacking context with one decorative layer above the content (z-20) and
 * below the QR code (z-30 in `TicketHolderBand`), so the code and its white
 * quiet zone are never tinted and stay scannable.
 *
 * The layer has three parts, all driven by `useHoloTilt`'s custom properties
 * (`--holo-x`, `--holo-y` where the light is, `--holo-a` how strongly):
 * - the foil: a rainbow sheen from the theme's chart tokens that flows with
 *   the light;
 * - the overprint: the event's mark ("SX32") and the brand's logo repeated
 *   diagonally, like the print of a CS2 holo sticker — an SVG tile used as a
 *   mask over the rainbow, so it carries no colour of its own (ADR-0008) and
 *   catches the light as it sweeps. The logo is fetched once after mount;
 *   until then only the mark is printed, and a brand without a usable logo
 *   gets its name in small letters instead;
 * - the glitter: a rainbow cut out through rings and dots scattered at
 *   random (a seeded tile, `holoSticker.ts`), shown only in a pool of light
 *   around the pointer, so each speck flashes in the colour under it — the
 *   sparkle of a holo glitter foil.
 *
 * Purely decorative (`aria-hidden`, no pointer events). Without motion
 * (`prefers-reduced-motion`) the composable attaches nothing and the layer
 * rests at a faint, still state. A revoked ticket gets no foil.
 */
const props = withDefaults(
    defineProps<{ holo?: boolean; eventMark?: string | null }>(),
    { holo: true, eventMark: null },
);

const card = ref<HTMLElement | null>(null);
const page = usePage();

if (props.holo) {
    useHoloTilt(card);
}

/**
 * The brand's logo for the overprint. Pending from the first render (the
 * server's too) when there is one to fetch, so the name is never printed
 * only to be swapped for the logo a moment later; null if there is none.
 */
const logoUrl = page.props.brand?.logoUrl ?? page.props.brand?.logoDarkUrl;
const logo = ref<LogoMark | null>(null);
const logoPending = ref(Boolean(props.holo && logoUrl));

onMounted(() => {
    if (!logoPending.value) {
        return;
    }

    void loadLogoMark(logoUrl).then((mark) => {
        logo.value = mark;
        logoPending.value = false;
    });
});

const overprint = computed(() =>
    overprintMask(
        props.eventMark,
        logoPending.value ? null : page.props.brand?.name,
        logo.value,
    ),
);
</script>

<template>
    <article
        ref="card"
        class="ticket-card relative isolate overflow-hidden rounded-surfaces-hero edge-surfaces border-border bg-surface-raised shadow-surfaces"
        :style="{ '--holo-print': overprint, '--holo-glitter': GLITTER_MASK }"
    >
        <slot />
        <div v-if="props.holo" class="ticket-holo" aria-hidden="true">
            <div class="holo-foil" />
            <div class="holo-print" />
            <div class="holo-glitter-pool"><div class="holo-glitter" /></div>
        </div>
    </article>
</template>

<style scoped>
.ticket-card {
    --holo-strength: 0.3;
    --holo-print-strength: 0.22;
    --holo-glitter-strength: 1;
    --holo-glitter-blend: normal;
}

:global(.dark) .ticket-card {
    --holo-strength: 0.3;
    --holo-print-strength: 0.3;
    --holo-glitter-strength: 1;
    --holo-glitter-blend: screen;
}

.ticket-holo {
    position: absolute;
    inset: 0;
    z-index: 20;
    pointer-events: none;
}

.ticket-holo > div {
    position: absolute;
    inset: 0;
}

/* The foil: a rainbow sheen that flows with the light. */
.holo-foil {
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

/* The glare under the light: strongest where the pointer is. */
.holo-foil::after {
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

/*
 * The overprint: SX32 / SXLAN repeated, cut out of a rainbow that runs the
 * other way than the foil, so the letters light up in their own colours as
 * the card tilts.
 */
.holo-print {
    mix-blend-mode: overlay;
    opacity: calc(var(--holo-print-strength) * (0.4 + var(--holo-a, 0.35)));
    background: linear-gradient(
        65deg,
        var(--chart-5),
        var(--accent),
        var(--chart-2),
        var(--chart-4),
        var(--chart-1),
        var(--chart-5)
    );
    background-size: 300% 300%;
    background-position: calc(100% - var(--holo-x, 50%)) var(--holo-y, 35%);
    -webkit-mask-image: var(--holo-print);
    mask-image: var(--holo-print);
    -webkit-mask-size: 260px 150px;
    mask-size: 260px 150px;
    -webkit-mask-repeat: repeat;
    mask-repeat: repeat;
}

/*
 * The glitter: the pool of light decides where it shows; inside it a
 * rainbow of the chart tokens with a short period, so neighbouring specks
 * flash in different colours, cut out through the scattered tile twice at
 * two scales that drift a little against each other with the tilt. Masks
 * only read alpha, so the pool's fall-off is drawn in the text token.
 */
.holo-glitter-pool {
    mix-blend-mode: var(--holo-glitter-blend);
    opacity: calc(var(--holo-glitter-strength) * var(--holo-a, 0.35));
    -webkit-mask-image: radial-gradient(
        circle at var(--holo-x, 50%) var(--holo-y, 35%),
        var(--text) 0,
        transparent 50%
    );
    mask-image: radial-gradient(
        circle at var(--holo-x, 50%) var(--holo-y, 35%),
        var(--text) 0,
        transparent 50%
    );
}

.holo-glitter {
    position: absolute;
    inset: 0;
    background: repeating-linear-gradient(
        125deg,
        var(--chart-5) 0,
        var(--chart-4) 14px,
        var(--chart-2) 28px,
        var(--chart-1) 42px,
        var(--chart-5) 56px
    );
    background-size: 200% 200%;
    background-position: var(--holo-x, 50%) calc(100% - var(--holo-y, 35%));
    -webkit-mask-image: var(--holo-glitter), var(--holo-glitter);
    mask-image: var(--holo-glitter), var(--holo-glitter);
    -webkit-mask-size:
        240px 240px,
        170px 170px;
    mask-size:
        240px 240px,
        170px 170px;
    -webkit-mask-position:
        calc(var(--holo-x, 50%) * 0.08) calc(var(--holo-y, 35%) * 0.06),
        calc(37px - var(--holo-x, 50%) * 0.05)
            calc(91px - var(--holo-y, 35%) * 0.04);
    mask-position:
        calc(var(--holo-x, 50%) * 0.08) calc(var(--holo-y, 35%) * 0.06),
        calc(37px - var(--holo-x, 50%) * 0.05)
            calc(91px - var(--holo-y, 35%) * 0.04);
}

@media (prefers-reduced-motion: reduce) {
    .holo-foil {
        opacity: calc(var(--holo-strength) * 0.6);
    }

    .holo-glitter-pool {
        opacity: calc(var(--holo-glitter-strength) * 0.15);
    }
}
</style>
