<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { page as matchPage } from '@/routes/competition/match';
import { matchStateLabel } from '../public/labels';
import { finishingOrder, lobbyLetter, placeText } from './grandPrix';

/**
 * The races of a Grand Prix stage with their finishing order (D-CMP-52,
 * ADR-0097), race by race and lobby by lobby: the public page's answer to
 * "who finished where".
 */
const props = defineProps<{
    matches: Konventix.Competition.Data.BracketMatchData[];
    grandPrix: Konventix.Competition.Data.GrandPrixDetailData;
    eventSlug: string;
    competitionSlug: string;
}>();

const races = computed(() => {
    const byRound = new Map<
        number,
        Konventix.Competition.Data.BracketMatchData[]
    >();

    for (const match of props.matches) {
        byRound.set(match.round, [...(byRound.get(match.round) ?? []), match]);
    }

    return [...byRound.entries()]
        .sort(([a], [b]) => a - b)
        .map(([round, matches]) => ({
            round,
            matches: matches.sort((a, b) => a.position - b.position),
        }));
});

function href(matchId: string): string {
    return matchPage({
        slug: props.eventSlug,
        competition: props.competitionSlug,
        match: matchId,
    }).url;
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <section
            v-for="race in races"
            :key="race.round"
            class="flex flex-col gap-2"
            :aria-label="$t('Race :round', { round: String(race.round) })"
        >
            <h3 class="text-sm font-medium text-text">
                {{
                    props.grandPrix.resultUnit === 'cup_points'
                        ? $t('Grand Prix :round', { round: String(race.round) })
                        : $t('Race :round', { round: String(race.round) })
                }}
            </h3>
            <div class="grid gap-3 sm:grid-cols-2">
                <article
                    v-for="match in race.matches"
                    :key="match.id"
                    class="flex flex-col gap-1 rounded-surfaces edge-surfaces border-border p-3 text-sm"
                >
                    <header class="flex items-center justify-between gap-2">
                        <Link
                            :href="href(match.id)"
                            class="font-medium text-text underline-offset-4 hover:underline"
                        >
                            {{
                                $t('Lobby :name', {
                                    name: lobbyLetter(match.position),
                                })
                            }}
                        </Link>
                        <span class="text-text-muted">
                            {{
                                match.disputed
                                    ? $t('In dispute')
                                    : matchStateLabel(match.state)
                            }}
                        </span>
                    </header>
                    <ol
                        v-if="match.state === 'finished'"
                        class="flex flex-col gap-0.5"
                    >
                        <li
                            v-for="row in finishingOrder(
                                match.sides,
                                props.grandPrix,
                            )"
                            :key="row.position"
                            class="flex justify-between gap-2"
                        >
                            <span
                                >{{ placeText(row.place) }}.
                                {{ row.teamName }}</span
                            >
                            <span class="text-text-muted tabular-nums">
                                {{
                                    row.points === null
                                        ? $t('DNF')
                                        : `${row.points} ${$t('pts')}`
                                }}
                            </span>
                        </li>
                    </ol>
                    <ul v-else class="flex flex-col gap-0.5 text-text-muted">
                        <li v-for="side in match.sides" :key="side.position">
                            {{ side.teamName ?? '—' }}
                        </li>
                    </ul>
                </article>
            </div>
        </section>
    </div>
</template>
