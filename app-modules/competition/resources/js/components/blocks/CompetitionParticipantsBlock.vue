<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useId } from 'vue';

/**
 * The "Participants" page block (D-CMP-46): the teams entered in a
 * competition and, under each name, its players as handles (ADR-0065) —
 * never real names, and the competition's page holds the full list. A player
 * without a handle (erased, or a profile that never arrived) is a neutral
 * "Player". Resolved by `CompetitionParticipantsBlock::resolve()`;
 * `found: false` renders nothing, an empty field says so.
 */
const props = defineProps<{
    found: boolean;
    heading: string | null;
    competitionName: string | null;
    competitionUrl: string | null;
    teamSize: number;
    entrants: number;
    maxEntrants: number | null;
    showMembers: boolean;
    teams: Konventix.Competition.Data.Blocks.ParticipantTeamData[];
    more: number;
}>();

const headingId = useId();
</script>

<template>
    <section
        v-if="props.found"
        class="flex flex-col gap-3"
        :aria-labelledby="headingId"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 :id="headingId" class="text-2xl font-semibold text-text">
                {{ props.heading ?? props.competitionName }}
            </h2>
            <p class="text-sm text-text-muted">
                <template v-if="props.maxEntrants !== null">{{
                    $t(':count / :max teams', {
                        count: String(props.entrants),
                        max: String(props.maxEntrants),
                    })
                }}</template>
                <template v-else>{{
                    $tChoice(
                        '{1} :count team|[0,*] :count teams',
                        props.entrants,
                    )
                }}</template>
            </p>
        </div>

        <p v-if="props.teams.length === 0" class="text-sm text-text-muted">
            {{ $t('No team signed up yet.') }}
        </p>

        <ul v-else class="grid gap-2 sm:grid-cols-2">
            <li
                v-for="(team, index) in props.teams"
                :key="index"
                class="rounded-surfaces-panel edge-surfaces border-border px-3 py-2"
            >
                <span class="font-medium text-text">{{ team.name }}</span>
                <span
                    v-if="team.incomplete"
                    class="ml-2 text-xs text-warning"
                    >{{ $t('not complete yet') }}</span
                >
                <ul
                    v-if="props.showMembers && team.members.length > 0"
                    class="flex flex-wrap gap-x-3 text-sm text-text-muted"
                >
                    <li v-for="(member, at) in team.members" :key="at">
                        <Link
                            v-if="member.handle && member.profileUrl"
                            :href="member.profileUrl"
                            class="underline underline-offset-4"
                            >@{{ member.handle }}</Link
                        >
                        <template v-else-if="member.handle"
                            >@{{ member.handle }}</template
                        >
                        <template v-else>{{ $t('Player') }}</template>
                    </li>
                </ul>
            </li>
        </ul>

        <p v-if="props.more > 0" class="text-sm text-text-muted">
            {{
                $tChoice(
                    '{1} …and one more team on the tournament page.|[2,*] …and :count more teams on the tournament page.',
                    props.more,
                )
            }}
        </p>

        <Link
            v-if="props.competitionUrl"
            :href="props.competitionUrl"
            class="text-sm text-text-muted underline underline-offset-4"
        >
            {{ $t('To the tournament') }}
        </Link>
    </section>
</template>
