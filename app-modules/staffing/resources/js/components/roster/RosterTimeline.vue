<script setup lang="ts">
import { computed } from 'vue';
import { groupByDay } from '../../lib/roster';
import ShiftRow from './ShiftRow.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;

/**
 * Placeholder for the timeline view (design §4.1, #130 Task 9): until the
 * grid lands it renders the grouped list, so the List / Timeline toggle
 * already works and keeps its contract (`roster` in, `edit` out).
 */
const props = defineProps<{
    roster: Konventix.Staffing.Data.RosterData;
}>();

const emit = defineEmits<{ edit: [Shift] }>();

const groups = computed(() =>
    groupByDay(props.roster.shifts, props.roster.event.days),
);
</script>

<template>
    <div class="flex flex-col gap-6" data-test="roster-timeline">
        <section
            v-for="group in groups"
            :key="group.key"
            class="flex flex-col gap-2"
        >
            <h2 class="text-base font-semibold">
                {{ group.label ?? $t('Other') }}
            </h2>
            <ShiftRow
                v-for="shift in group.shifts"
                :key="shift.id"
                :shift="shift"
                :roster="roster"
                @edit="emit('edit', $event)"
            />
        </section>
    </div>
</template>
