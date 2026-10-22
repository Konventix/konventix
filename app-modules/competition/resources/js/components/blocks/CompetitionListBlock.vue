<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useId } from 'vue';
import CompetitionCard from './CompetitionCard.vue';

/**
 * The "Competitions of an event" page block (D-CMP-46): the event's
 * competitions, each with its signup state, close, utilisation and a button
 * to its page. Resolved by `CompetitionListBlock::resolve()`; `found: false`
 * (an event the block may not show) and an event without competitions render
 * nothing rather than an empty box on a public page.
 */
const props = defineProps<{
    found: boolean;
    heading: string | null;
    eventName: string | null;
    eventUrl: string | null;
    timezone: string | null;
    competitions: Konventix.Competition.Data.Blocks.CompetitionCardData[];
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.found && props.competitions.length > 0"
        class="flex flex-col gap-4"
        :aria-labelledby="headingId"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 :id="headingId" class="text-2xl font-semibold text-text">
                {{ props.heading ?? props.eventName ?? $t('Tournaments') }}
            </h2>
            <Link
                v-if="props.eventUrl"
                :href="props.eventUrl"
                class="text-sm text-text-muted underline underline-offset-4"
            >
                {{ $t('All tournaments') }}
            </Link>
        </div>

        <ul class="flex flex-col gap-3">
            <li
                v-for="competition in props.competitions"
                :key="competition.slug"
            >
                <CompetitionCard
                    :competition="competition"
                    :timezone="props.timezone"
                />
            </li>
        </ul>
    </section>
</template>
