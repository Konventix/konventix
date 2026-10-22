<script setup lang="ts">
import { Check } from '@lucide/vue';
import CategoryLegend from './CategoryLegend.vue';
import type { PlaceCounts } from './publicSeatplan';

/**
 * The key to the public seat plan (D-RES-07): the categories (name, colour
 * and symbol come from `CategoryLegend`, none of them dimmed — nobody is
 * choosing) and what free, taken, not available and the viewer's own place
 * look like, each with its count. Every state is a word beside its swatch
 * and the swatches differ in pattern, not in colour alone (ADR-0055): taken
 * is hatched, not available cross-hatched, the viewer's own carries the
 * check. The swatches are plain CSS over the design tokens, not the scene's
 * SVG patterns, whose units are millimetres of the plan.
 *
 * A row ticket's places (ADR-0090, D-RES-14) are their own line, "Blocked by row
 * ticket", with the cross-hatch of any place nobody can take; the viewer's own
 * row, outlined on the plan, is the last line when they have one.
 */
type Category = Konventix.Resources.Data.CategoryData;

defineProps<{
    categories: Category[];
    counts: PlaceCounts;
    hasOwn: boolean;
    /** The viewer has a row ticket whose row is outlined on the plan. */
    hasOwnRow?: boolean;
}>();

const SWATCH =
    'inline-block size-3.5 rounded-controls-sm edge-controls border-border';
const HATCH =
    'repeating-linear-gradient(45deg, var(--text-muted) 0 2px, transparent 2px 5px)';
const CROSS_HATCH = `${HATCH}, repeating-linear-gradient(-45deg, var(--text-muted) 0 2px, transparent 2px 5px)`;
</script>

<template>
    <div class="flex flex-col gap-2">
        <CategoryLegend
            v-if="categories.length > 0"
            :categories="categories"
            :claim-resource-type-ids="categories.map((category) => category.id)"
        />
        <ul
            class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-muted"
            :aria-label="$t('Place status')"
        >
            <li class="inline-flex items-center gap-1" data-legend="free">
                <span :class="SWATCH" aria-hidden="true" />
                {{ $t('Free') }} ({{ counts.free }})
            </li>
            <li class="inline-flex items-center gap-1" data-legend="taken">
                <span
                    :class="SWATCH"
                    :style="{ background: HATCH }"
                    aria-hidden="true"
                />
                {{ $t('Taken') }} ({{ counts.occupied }})
            </li>
            <li
                v-if="counts.blocked > 0"
                class="inline-flex items-center gap-1"
                data-legend="unavailable"
            >
                <span
                    :class="SWATCH"
                    :style="{ background: CROSS_HATCH }"
                    aria-hidden="true"
                />
                {{ $t('Unavailable') }} ({{ counts.blocked }})
            </li>
            <li
                v-if="counts.rowBlocked > 0"
                class="inline-flex items-center gap-1"
                data-legend="row-blocked"
            >
                <span
                    :class="SWATCH"
                    :style="{ background: CROSS_HATCH }"
                    aria-hidden="true"
                />
                {{ $t('Blocked by row ticket') }} ({{ counts.rowBlocked }})
            </li>
            <li
                v-if="hasOwn"
                class="inline-flex items-center gap-1 text-success"
                data-legend="mine"
            >
                <span
                    :class="SWATCH"
                    class="inline-flex items-center justify-center bg-success text-success-contrast"
                    aria-hidden="true"
                >
                    <Check class="size-2.5" />
                </span>
                {{ $t('Yours') }}
            </li>
            <li
                v-if="hasOwnRow"
                class="inline-flex items-center gap-1 text-text"
                data-legend="own-row"
            >
                <span
                    :class="SWATCH"
                    :style="{ borderColor: 'var(--accent)' }"
                    aria-hidden="true"
                />
                {{ $t('Your row') }}
            </li>
        </ul>
    </div>
</template>
