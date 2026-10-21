<script setup lang="ts">
import { computed, useId } from 'vue';
import CompetitionCard from './CompetitionCard.vue';

/**
 * The "Competition" page block (D-CMP-46): one competition as a widget, under
 * the editor's heading or — by default — its own name. When the heading is
 * the name, the card does not print it a second time. Resolved by
 * `CompetitionWidgetBlock::resolve()`; `found: false` renders nothing.
 */
const props = defineProps<{
    found: boolean;
    heading: string | null;
    eventName: string | null;
    timezone: string | null;
    competition: Konventix.Competition.Data.Blocks.CompetitionCardData | null;
}>();

const headingId = useId();

const heading = computed(
    () => props.heading ?? props.competition?.name ?? null,
);
</script>

<template>
    <section
        v-if="props.found && props.competition"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <h2 :id="headingId" class="text-2xl font-semibold text-text">
            {{ heading }}
        </h2>
        <CompetitionCard
            :competition="props.competition"
            :timezone="props.timezone"
            :show-name="heading !== props.competition.name"
        />
    </section>
</template>
