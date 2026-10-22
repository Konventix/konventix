<script setup lang="ts">
import { Compass, Minus, Plus, RotateCcw, RotateCw, Scan } from '@lucide/vue';
import { ref, watch } from 'vue';
import { orientationAnnouncement } from './labels';
import type { Orientation } from './transform';
import { IDENTITY_ORIENTATION } from './transform';

/**
 * The scene's three 44 px zoom buttons (design §7.4; ADR-0055 target
 * size), overlaid in the scene's bottom-right corner. Split out of
 * `SeatPlanScene.vue` in the 2026-09-21 bugfix round purely for size.
 *
 * With `rotatable` (a host that offers the organiser's point of view,
 * D-RES-02 — the booking picker and the plan editor do not) three more
 * buttons turn the view a quarter turn either way or back to the plan's
 * own orientation, in the bottom-left corner. They are native buttons,
 * so Tab, Enter and Space work, with the same 44 px target and an
 * accessible name each. The turn is announced in a polite live region
 * ("View rotated by 180°") whenever `orientation` changes — not on first
 * render, a screen reader should not read the state it was just given.
 */
const props = withDefaults(
    defineProps<{ rotatable?: boolean; orientation?: Orientation }>(),
    { rotatable: false, orientation: () => IDENTITY_ORIENTATION },
);

defineEmits<{
    zoomIn: [];
    zoomOut: [];
    reset: [];
    rotateLeft: [];
    rotateRight: [];
    resetRotation: [];
}>();

const announcement = ref('');

watch(
    () => props.orientation.quarterTurns,
    () => {
        announcement.value = orientationAnnouncement(props.orientation);
    },
);

const buttonClass =
    'inline-flex size-11 items-center justify-center rounded-controls edge-controls border-border bg-surface text-text shadow-controls-flat hover:bg-subtle';
</script>

<template>
    <div class="absolute right-3 bottom-3 flex flex-col gap-1 print:hidden">
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Zoom in')"
            @click="$emit('zoomIn')"
        >
            <Plus class="size-4" />
        </button>
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Zoom out')"
            @click="$emit('zoomOut')"
        >
            <Minus class="size-4" />
        </button>
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Show the whole plan')"
            @click="$emit('reset')"
        >
            <Scan class="size-4" />
        </button>
    </div>

    <div
        v-if="rotatable"
        class="absolute bottom-3 left-3 flex gap-1 print:hidden"
        role="group"
        :aria-label="$t('Rotate the view')"
    >
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Rotate the view left')"
            data-rotate="left"
            @click="$emit('rotateLeft')"
        >
            <RotateCcw class="size-4" />
        </button>
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Rotate the view right')"
            data-rotate="right"
            @click="$emit('rotateRight')"
        >
            <RotateCw class="size-4" />
        </button>
        <button
            type="button"
            :class="buttonClass"
            :aria-label="$t('Reset the rotation')"
            data-rotate="reset"
            @click="$emit('resetRotation')"
        >
            <Compass class="size-4" />
        </button>
    </div>

    <p v-if="rotatable" role="status" class="sr-only">{{ announcement }}</p>
</template>
