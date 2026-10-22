<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { page as teamPage } from '@/routes/competition/team';
import PersonHandle from './PersonHandle.vue';

/**
 * Who is in, and who would like to be (design §5.3, §10): the entered teams
 * with their rosters, and beside them the public "interested to play" list,
 * so people looking for a team and teams looking for people read the same
 * screen. People are handles, never real names (ADR-0065).
 */
const props = defineProps<{
    eventSlug: string;
    competitionSlug: string;
    teams: Konventix.Competition.Data.EnteredTeamData[];
    interested: Konventix.Competition.Data.InterestedPersonData[];
}>();

function href(teamId: string): string {
    return teamPage({
        slug: props.eventSlug,
        competition: props.competitionSlug,
        team: teamId,
    }).url;
}
</script>

<template>
    <div class="grid gap-6 md:grid-cols-2">
        <section class="flex flex-col gap-3" aria-labelledby="teams-heading">
            <h2 id="teams-heading" class="text-lg font-medium text-text">
                {{
                    $tChoice(
                        '{1} Team (:count)|[0,*] Teams (:count)',
                        props.teams.length,
                        { count: String(props.teams.length) },
                    )
                }}
            </h2>

            <p v-if="props.teams.length === 0" class="text-sm text-text-muted">
                {{ $t('No team signed up yet.') }}
            </p>

            <ul v-else class="flex flex-col gap-2">
                <li
                    v-for="team in props.teams"
                    :key="team.teamId"
                    class="rounded-surfaces-panel edge-surfaces border-border px-3 py-2"
                >
                    <Link
                        :href="href(team.teamId)"
                        class="font-medium text-text underline-offset-4 hover:underline"
                        >{{ team.name }}</Link
                    >
                    <span
                        v-if="team.state === 'incomplete'"
                        class="ml-2 text-xs text-warning"
                        >{{ $t('not complete yet') }}</span
                    >
                    <span
                        v-else-if="team.state === 'checked_in'"
                        class="ml-2 text-xs text-success"
                        >{{ $t('checked in') }}</span
                    >
                    <ul
                        v-if="team.members.length > 0"
                        class="flex flex-wrap gap-x-3 text-sm text-text-muted"
                        :aria-label="$t('Players')"
                    >
                        <li v-for="(member, at) in team.members" :key="at">
                            <PersonHandle :person="member" />
                        </li>
                    </ul>
                </li>
            </ul>
        </section>

        <section
            class="flex flex-col gap-3"
            aria-labelledby="interested-heading"
        >
            <h2 id="interested-heading" class="text-lg font-medium text-text">
                {{
                    $tChoice(
                        '{1} Looking for a team (:count)|[0,*] Looking for a team (:count)',
                        props.interested.length,
                        { count: String(props.interested.length) },
                    )
                }}
            </h2>

            <p
                v-if="props.interested.length === 0"
                class="text-sm text-text-muted"
            >
                {{ $t('Nobody on the list.') }}
            </p>

            <ul v-else class="flex flex-col gap-1">
                <li
                    v-for="(person, index) in props.interested"
                    :key="index"
                    class="text-sm text-text"
                >
                    <PersonHandle :person="person" />
                    <span v-if="person.note" class="text-text-muted">
                        – {{ person.note }}</span
                    >
                </li>
            </ul>
        </section>
    </div>
</template>
