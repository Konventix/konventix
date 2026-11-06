<script setup lang="ts">
import { defineAsyncComponent } from 'vue';

/**
 * Resources' contribution to Event's `event.landing.after` slot: the published
 * plans of an ended event, each drawn by the `public-seatplan` block, so a past
 * event's page shows where people sat. Nothing renders when the list is empty,
 * which is every event that has not ended.
 *
 * A slot's component loads on every event page, so the block is loaded only
 * when there is a plan to draw: a page that is still selling doesn't fetch it.
 */
const PublicSeatplanBlock = defineAsyncComponent(
    () => import('./blocks/PublicSeatplanBlock.vue'),
);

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
