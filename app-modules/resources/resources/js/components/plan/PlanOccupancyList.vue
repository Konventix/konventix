<script setup lang="ts">
import { computed } from 'vue';
import { planTree } from './geometry';
import { placeLabel } from './labels';
import { holderText, occupancyStateText } from './placeStates';

/**
 * The plan's places as buttons (D-RES-04, ADR-0055): zone → group → place,
 * each with its state in words and its holder as far as the viewer may know
 * them — the keyboard and screen-reader alternative to the SVG, which is an
 * image with a pointer. Activating a place opens its details
 * (`PlanPlaceDetails`) and rings it on the plan. Like the picker's list, it
 * ignores the orientation: it is a list, not a map.
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const props = defineProps<{
    plan: Plan;
    occupancy: Record<string, OccupancyPlace>;
    selectedId: string | null;
}>();

defineEmits<{ select: [placeId: string] }>();

const tree = computed(() => planTree(props.plan.document));

function describe(id: string, label: string): string {
    const entry = props.occupancy[id];

    return [label, occupancyStateText(entry?.state), holderText(entry)]
        .filter(Boolean)
        .join('. ');
}
</script>

<template>
    <div class="flex flex-col gap-6">
        <p v-if="tree.length === 0" class="text-sm text-text-muted">
            {{ $t('This plan has no places yet.') }}
        </p>
        <section
            v-for="zone in tree"
            :key="zone.id || 'loose'"
            class="flex flex-col gap-3"
            :aria-labelledby="`occupancy-zone-${plan.id}-${zone.id || 'loose'}`"
        >
            <h3
                :id="`occupancy-zone-${plan.id}-${zone.id || 'loose'}`"
                class="text-base font-medium"
            >
                {{ zone.label }}
            </h3>
            <div
                v-for="group in zone.groups"
                :key="group.id || 'loose'"
                class="flex flex-col gap-2"
            >
                <h4 class="text-sm text-text-muted">{{ group.label }}</h4>
                <ul class="flex flex-wrap gap-2">
                    <li v-for="element in group.places" :key="element.id">
                        <button
                            type="button"
                            class="inline-flex min-h-11 min-w-11 flex-col items-center justify-center rounded-controls edge-controls border-border px-3 py-1 text-sm shadow-controls-flat aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent"
                            :aria-pressed="selectedId === element.id"
                            :aria-label="
                                describe(element.id, placeLabel(element))
                            "
                            :data-state="occupancy[element.id]?.state ?? 'free'"
                            @click="$emit('select', element.id)"
                        >
                            <span class="font-medium">{{
                                placeLabel(element)
                            }}</span>
                            <span class="text-xs">{{
                                occupancyStateText(occupancy[element.id]?.state)
                            }}</span>
                        </button>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
