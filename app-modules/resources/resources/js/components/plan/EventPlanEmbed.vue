<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { Skeleton } from '@/components/ui/skeleton';
import EmbeddedPlanView from './EmbeddedPlanView.vue';
import { useEventPlanData } from './useEventPlanData';

/**
 * The organiser's plan view for a page that is not the plan view (F3c,
 * D-RES-04): it loads the event's plan data when it is mounted
 * (`useEventPlanData`), shows a skeleton while that runs and then
 * `EmbeddedPlanView`. Everything the embedding is told (`surface`,
 * `highlightedPlaceIds`, `poll`, …) is `EmbeddedPlanView`'s and passes
 * through, and so does its `place-actions` slot.
 *
 * Without `view-resources` it renders nothing at all — not an error: the
 * hosts check the capability before they mount it, and this is the second
 * line of that. An event with no published plan says so.
 */
const props = withDefaults(
    defineProps<{
        eventId: string;
        surface: string;
        highlightedPlaceIds?: string[];
        poll?: boolean;
        presetActions?: boolean;
        legend?: boolean;
        list?: boolean;
        compact?: boolean;
    }>(),
    {
        highlightedPlaceIds: () => [],
        poll: true,
        presetActions: false,
        legend: false,
        list: false,
        compact: false,
    },
);

defineEmits<{ place: [placeId: string] }>();

const { view, status, load } = useEventPlanData(() => props.eventId);
const inner = ref<InstanceType<typeof EmbeddedPlanView> | null>(null);

onMounted(load);

defineExpose({
    /** Ask for the occupancy now — after a placement, say. */
    refreshOccupancy: (): Promise<void> =>
        inner.value?.refreshOccupancy() ?? Promise.resolve(),
});
</script>

<template>
    <div data-test="event-plan-embed">
        <Skeleton
            v-if="status === 'idle' || status === 'loading'"
            :class="compact ? 'h-72 w-full' : 'h-[55vh] min-h-80 w-full'"
        />
        <p
            v-else-if="status === 'failed'"
            role="status"
            class="text-sm text-text-muted"
        >
            {{ $t('The plan could not be loaded.') }}
        </p>
        <template v-else-if="status === 'ready' && view">
            <p
                v-if="view.plans.length === 0"
                role="status"
                class="text-sm text-text-muted"
            >
                {{ $t('No seat plan has been published for this event yet.') }}
            </p>
            <EmbeddedPlanView
                v-else
                ref="inner"
                :view="view"
                :surface="surface"
                :highlighted-place-ids="highlightedPlaceIds"
                :poll="poll"
                :preset-actions="presetActions"
                :legend="legend"
                :list="list"
                :compact="compact"
                @place="$emit('place', $event)"
            >
                <template
                    v-if="$slots['place-actions']"
                    #place-actions="slotProps"
                >
                    <slot name="place-actions" v-bind="slotProps" />
                </template>
            </EmbeddedPlanView>
        </template>
    </div>
</template>
