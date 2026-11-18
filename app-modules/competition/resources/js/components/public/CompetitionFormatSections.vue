<script setup lang="ts">
import BracketView from '../bracket/BracketView.vue';
import GrandPrixRaces from '../grandprix/GrandPrixRaces.vue';
import GrandPrixStandings from '../grandprix/GrandPrixStandings.vue';
import ScheduleList from './ScheduleList.vue';
import ScoreEntryForm from './ScoreEntryForm.vue';
import Standings from './Standings.vue';

/**
 * What the competition's format shows: the leaderboard with its score form,
 * the Grand Prix races and standings, or the bracket, schedule and standings.
 * `shownIsCurrent` is decided by the page (a score goes to the running stage).
 * A competition with one stage shows no hint of a next one (#799): the Grand
 * Prix table drops its "Advances" marks.
 */
const props = defineProps<{
    page: Konventix.Competition.Data.CompetitionPageData;
    shownIsCurrent: boolean;
}>();
</script>

<template>
    <template v-if="props.page.competition.format === 'leaderboard'">
        <ScoreEntryForm
            v-if="props.page.viewer.canSubmitScore && shownIsCurrent"
            :competition="props.page.competition"
            :entrant-id="props.page.viewer.entrantId"
        />

        <section class="flex flex-col gap-3" aria-labelledby="board-heading">
            <h2 id="board-heading" class="text-lg font-medium text-text">
                {{ $t('Leaderboard') }}
            </h2>
            <Standings
                :standings="props.page.standings"
                :unit="props.page.competition.unit"
                :decimals="props.page.competition.decimals"
            />
        </section>
    </template>

    <template
        v-else-if="
            props.page.competition.format === 'grand_prix' &&
            props.page.competition.grandPrix
        "
    >
        <section class="flex flex-col gap-3" aria-labelledby="races-heading">
            <h2 id="races-heading" class="text-lg font-medium text-text">
                {{ $t('Races') }}
            </h2>
            <GrandPrixRaces
                v-if="props.page.bracket"
                :matches="props.page.bracket.matches"
                :grand-prix="props.page.competition.grandPrix"
                :event-slug="props.page.event.slug"
                :competition-slug="props.page.competition.slug"
            />
            <p v-else class="text-sm text-text-muted">
                {{ $t('The lobbies are drawn after signup closes.') }}
            </p>
        </section>

        <GrandPrixStandings
            :standings="props.page.standings"
            :grand-prix="props.page.competition.grandPrix"
            :show-advance="props.page.stages.length > 1"
        />
    </template>

    <template v-else>
        <section class="flex flex-col gap-3" aria-labelledby="bracket-heading">
            <h2 id="bracket-heading" class="text-lg font-medium text-text">
                {{ $t('Bracket') }}
            </h2>
            <BracketView
                v-if="props.page.bracket"
                :bracket="props.page.bracket"
                :event-slug="props.page.event.slug"
                :competition-slug="props.page.competition.slug"
                :event-timezone="props.page.event.timezone"
            />
            <p v-else class="text-sm text-text-muted">
                {{ $t('The bracket is drawn after signup closes.') }}
            </p>
        </section>

        <ScheduleList
            v-if="props.page.bracket"
            :event-slug="props.page.event.slug"
            :competition-slug="props.page.competition.slug"
            :matches="props.page.bracket.matches"
            :event-timezone="props.page.event.timezone"
        />

        <section
            class="flex flex-col gap-3"
            aria-labelledby="standings-heading"
        >
            <h2 id="standings-heading" class="text-lg font-medium text-text">
                {{ $t('Standings') }}
            </h2>
            <Standings :standings="props.page.standings" :unit="null" />
        </section>
    </template>
</template>
