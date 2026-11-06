<script setup lang="ts">
import PublicSeatplanBlock from './blocks/PublicSeatplanBlock.vue';

/**
 * Resources' contribution to Event's `event.landing.after` slot: the published
 * plans of an ended event, each drawn by the `public-seatplan` block, so a past
 * event's page shows where people sat. Nothing renders when the list is empty,
 * which is every event that has not ended.
 */
const props = defineProps<{
    plans: Konventix.Resources.Data.PublicSeatplanResolvedData[];
}>();
</script>

<template>
    <div
        v-if="props.plans.length > 0"
        class="flex flex-col gap-8"
        data-event-seatplans
    >
        <PublicSeatplanBlock
            v-for="plan in props.plans"
            :key="plan.planUrl ?? ''"
            v-bind="plan"
        />
    </div>
</template>
