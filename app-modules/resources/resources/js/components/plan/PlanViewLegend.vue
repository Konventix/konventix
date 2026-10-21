<script setup lang="ts">
import CategoryLegend from './CategoryLegend.vue';

/**
 * What the colours and hatching of the organiser's plan mean (D-RES-04): the
 * event's categories (colour and name — name always, colour is never the only
 * cue, ADR-0055) and the two states a place can be drawn in besides free.
 * `large` is the beamer's: text readable from the back of a hall.
 *
 * "Taken" and "Not available" share a muted, hatched look on the plan; the
 * details of a place and the list say which one it is, in words.
 *
 * One row while it fits (the two lists side by side), wrapping beyond that —
 * the printed sheet has one page to spare. `print-color-adjust: exact`: the
 * category swatches are backgrounds, which a browser leaves out of a printout
 * unless the person ticked "background graphics", and a legend without its
 * colours is not one.
 */
type Category = Konventix.Resources.Data.CategoryData;

defineProps<{ categories: Category[]; large?: boolean }>();
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-x-6 gap-y-1 [print-color-adjust:exact]"
        :aria-label="$t('Legend')"
        role="group"
    >
        <CategoryLegend
            :categories="categories"
            :claim-resource-type-ids="categories.map((c) => c.id)"
            :large="large"
        />
        <ul
            class="flex flex-wrap text-text-muted"
            :class="large ? 'gap-5 text-lg' : 'gap-3 text-xs'"
            :aria-label="$t('Place states')"
        >
            <li class="inline-flex items-center gap-1">
                <svg
                    class="shrink-0"
                    :class="large ? 'size-5' : 'size-3'"
                    viewBox="0 0 10 10"
                    aria-hidden="true"
                >
                    <rect
                        width="10"
                        height="10"
                        fill="var(--surface-muted)"
                        stroke="var(--border)"
                    />
                    <path
                        d="M0 10 L10 0 M-2 4 L4 -2 M6 12 L12 6"
                        stroke="var(--text-muted)"
                        stroke-width="1.5"
                    />
                </svg>
                {{ $t('Taken (booked or held) or not available') }}
            </li>
        </ul>
    </div>
</template>
