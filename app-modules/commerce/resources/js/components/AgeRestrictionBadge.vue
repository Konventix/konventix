<script setup lang="ts">
import { computed } from 'vue';
import { ageRestrictionLabel } from '../lib/labels';

/**
 * The youth-protection mark of a shop product (D-COM-33): a small "16+" /
 * "18+" badge with the sentence for assistive technology and as a tooltip.
 * Renders nothing for an unrestricted product. The shop only shows the mark;
 * the check that the person collecting is old enough belongs to the handover.
 */
const props = defineProps<{
    restriction: Konventix.Commerce.Enums.AgeRestriction | null | undefined;
}>();

const restricted = computed(
    () =>
        props.restriction !== null &&
        props.restriction !== undefined &&
        props.restriction !== 'none',
);

const label = computed(() =>
    props.restriction ? ageRestrictionLabel(props.restriction) : '',
);
</script>

<template>
    <span
        v-if="restricted"
        class="inline-flex shrink-0 items-center rounded-controls-pill edge-controls-flat bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning-contrast shadow-controls-flat"
        :title="label"
        data-test="age-restriction"
    >
        <span aria-hidden="true">{{ props.restriction }}+</span>
        <span class="sr-only">{{ label }}</span>
    </span>
</template>
