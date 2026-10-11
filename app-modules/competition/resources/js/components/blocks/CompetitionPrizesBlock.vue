<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useId } from 'vue';
import PrizeShowcase from '../public/PrizeShowcase.vue';

/**
 * The "Competition prizes" page block (competition sponsors and prizes
 * design §5): the competition page's prize cards and sponsor row under the
 * block's heading — or the competition's name — with a link to the
 * competition. Resolved by `CompetitionPrizesBlock::resolve()`; renders
 * nothing when there is nothing to show.
 */
const props = defineProps<{
    heading: string | null;
    competitionName: string | null;
    competitionUrl: string | null;
    prizes: Konventix.Competition.Data.PrizeData[];
    sponsors: Konventix.Platform.Data.SponsorDisplayData[];
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.prizes.length > 0 || props.sponsors.length > 0"
        class="flex flex-col gap-6"
        :aria-labelledby="headingId"
    >
        <div class="flex flex-col gap-1">
            <h2 :id="headingId" class="text-2xl font-semibold text-text">
                {{ props.heading ?? props.competitionName }}
            </h2>
            <Link
                v-if="props.competitionUrl"
                :href="props.competitionUrl"
                class="text-sm text-text-muted underline underline-offset-4"
            >
                {{ $t('To the tournament') }}
            </Link>
        </div>
        <PrizeShowcase :prizes="props.prizes" :sponsors="props.sponsors" />
    </section>
</template>
