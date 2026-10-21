<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { placeLabel } from './labels';
import { holderText, occupancyStateText } from './placeStates';

/**
 * The place the organiser tapped on the plan or chose in the list (D-RES-04):
 * its label, category, state in words and — as far as the viewer's
 * capability allows it, which the server decided when it built the occupancy
 * — who has it, with a link to the registration for a viewer who may open
 * one. A polite live region, so a screen reader hears what a tap opened.
 * Read-only: moving or releasing a seat is the seat assignment's (F3c).
 */
type Element = Konventix.Resources.Data.PlanElementData;
type Category = Konventix.Resources.Data.CategoryData;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const props = defineProps<{
    place: Element | null;
    categories: Category[];
    occupancy: OccupancyPlace | undefined;
}>();

defineEmits<{ close: [] }>();

const category = computed(
    () =>
        props.categories.find((c) => c.id === props.place?.resourceTypeId)
            ?.name ?? null,
);
const holder = computed(() => holderText(props.occupancy));
</script>

<template>
    <div role="status" aria-live="polite" data-test="place-details">
        <div
            v-if="place"
            class="flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-3 text-sm shadow-surfaces-flat"
        >
            <span class="font-semibold text-text">{{ placeLabel(place) }}</span>
            <span v-if="category" class="text-text-muted">{{ category }}</span>
            <span class="text-text">{{
                occupancyStateText(occupancy?.state)
            }}</span>
            <span v-if="holder" class="text-text" data-test="place-holder">
                <Link
                    v-if="occupancy?.registrationUrl"
                    :href="occupancy.registrationUrl"
                    class="underline underline-offset-4"
                >
                    {{ holder }}
                </Link>
                <template v-else>{{ holder }}</template>
            </span>
            <div class="ml-auto flex flex-wrap items-center gap-3">
                <slot name="actions" />
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center text-text-muted underline underline-offset-4 hover:text-text"
                    @click="$emit('close')"
                >
                    {{ $t('Close details') }}
                </button>
            </div>
        </div>
    </div>
</template>
