<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { formatDateTime } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { start as startMatch } from '@/routes/admin/competition-matches';
import { close } from '@/routes/admin/competition-stages';
import {
    chat as chatInbox,
    checkIn as competitionCheckIn,
    desk as deskRoute,
    edit as editCompetition,
    entrants as competitionEntrants,
} from '@/routes/admin/competitions';
import DisputeList from '../../../../components/admin/desk/DisputeList.vue';
import MatchBoard from '../../../../components/admin/desk/MatchBoard.vue';
import ResultDialog from '../../../../components/admin/desk/ResultDialog.vue';
import type { ResultMode } from '../../../../components/admin/desk/ResultDialog.vue';
import ScheduleMatchDialog from '../../../../components/admin/desk/ScheduleMatchDialog.vue';
import SeedingPanel from '../../../../components/admin/desk/SeedingPanel.vue';
import ServerResultQueue from '../../../../components/admin/desk/ServerResultQueue.vue';
import StandingsTable from '../../../../components/admin/desk/StandingsTable.vue';
import SwissRoundPanel from '../../../../components/admin/desk/SwissRoundPanel.vue';
import VerificationQueue from '../../../../components/admin/desk/VerificationQueue.vue';
import GrandPrixStandings from '../../../../components/grandprix/GrandPrixStandings.vue';
import { consoleStatusLabel } from '../../../../components/public/labels';

/**
 * The tournament desk (design §9, D-CMP-20, D-CMP-21): one competition as
 * the people running it see it on the day.
 *
 * Top to bottom in the order a desk needs it: the open disputes first,
 * because each one holds the bracket up; then the seeding and the draw; the
 * matches round by round, with the per-round "schedule all at" and the
 * record, correct and resolve dialogs; the standings; and for a leaderboard
 * the verification queue instead of a bracket.
 *
 * Check-in keeps its own screen (§14: "§9's slice may fold the panel in or
 * link to it") because it is worked at a table by the door; the desk links to
 * it and shows how far it has got. The rosters — rename a team, add, remove
 * or move a player — live on the entrants screen, which is `ManageEntrants`.
 *
 * A refused action (a draw after a result, a record on a disputed match)
 * comes back as an error on `desk` and is shown above everything else.
 * Console copy is English.
 */
type Match = Konventix.Competition.Data.DeskMatchData;

const props = defineProps<{
    desk: Konventix.Competition.Data.TournamentDeskData;
    /** #819: other modules' panels for the desk (`competition.desk.check-in`: Resources' seat locator). */
    slots: Konventix.Competition.Data.CompetitionSlotData[];
}>();

/**
 * #819: "Show seats" on a match hands both rosters to the seat locator, the
 * way the check-in desk hands one team's. A second press on the same match
 * closes it.
 */
const seatsMatchId = ref<string | null>(null);
const seatsMatch = computed(
    () =>
        props.desk.matches.find((match) => match.id === seatsMatchId.value) ??
        null,
);
const seatsMembers = computed(() =>
    (seatsMatch.value?.sides ?? []).flatMap((side) => side.members),
);
const seatsTitle = computed(() =>
    (seatsMatch.value?.sides ?? [])
        .map((side) => side.teamName ?? '—')
        .join(' vs '),
);

function toggleSeats(match: Match): void {
    seatsMatchId.value = seatsMatchId.value === match.id ? null : match.id;
}

const page = usePage();

/**
 * #818: GameOps' session page links here with `?match=`; the desk has opened
 * that match's stage, and this brings its row into view and marks it for a
 * moment.
 */
onMounted(() => {
    const matchId = new URLSearchParams(window.location.search).get('match');

    if (matchId === null || matchId === '') {
        return;
    }

    const row = document.querySelector<HTMLElement>(
        `[data-match-id="${CSS.escape(matchId)}"]`,
    );

    if (row === null) {
        return;
    }

    row.scrollIntoView({ block: 'center' });
    row.classList.add('ring-2', 'ring-accent', 'rounded-sm');
    window.setTimeout(
        () => row.classList.remove('ring-2', 'ring-accent', 'rounded-sm'),
        4000,
    );
});

const deskError = computed(
    () => (page.props.errors as Record<string, string | undefined>).desk,
);

const resultOpen = ref(false);
const resultMode = ref<ResultMode>('record');
const scheduleOpen = ref(false);
const selected = ref<Match | null>(null);

function openResult(match: Match, mode: ResultMode): void {
    selected.value = match;
    resultMode.value = mode;
    resultOpen.value = true;
}

function openSchedule(match: Match): void {
    selected.value = match;
    scheduleOpen.value = true;
}

function start(match: Match): void {
    router.post(startMatch(match.id).url, {}, { preserveScroll: true });
}

const stage = computed(() => props.desk.stage);
</script>

<template>
    <Head :title="$t('Desk — :name', { name: props.desk.name })" />

    <div class="flex w-full flex-col gap-6 p-4">
        <Heading
            as="h1"
            :title="$t('Desk — :name', { name: props.desk.name })"
            :description="
                $t(
                    'Status: :status. :field in the field, :checkedIn checked in.',
                    {
                        status: consoleStatusLabel(props.desk.status),
                        field: String(props.desk.field.length),
                        checkedIn: String(props.desk.checkedIn),
                    },
                )
            "
        />

        <nav
            class="flex flex-wrap gap-4 text-sm"
            :aria-label="$t('Competition')"
        >
            <Link
                :href="editCompetition(props.desk.competitionId).url"
                class="underline underline-offset-4 hover:text-accent"
                >{{ $t('Settings') }}</Link
            >
            <Link
                :href="competitionEntrants(props.desk.competitionId).url"
                class="underline underline-offset-4 hover:text-accent"
                >{{ $t('Entrants and rosters') }}</Link
            >
            <Link
                v-if="props.desk.powers.checkInEntrants"
                :href="competitionCheckIn(props.desk.competitionId).url"
                class="underline underline-offset-4 hover:text-accent"
                >{{ $t('Check-in desk') }}</Link
            >
            <Link
                v-if="props.desk.powers.chatInbox"
                :href="chatInbox(props.desk.competitionId).url"
                class="underline underline-offset-4 hover:text-accent"
                >{{ $t('Chat inbox') }}</Link
            >
        </nav>

        <nav
            v-if="props.desk.stages.length > 1"
            class="flex flex-wrap gap-2"
            :aria-label="$t('Stages')"
        >
            <Link
                v-for="each in props.desk.stages"
                :key="each.id"
                :href="`${deskRoute(props.desk.competitionId).url}?stage=${each.id}`"
                class="rounded-md border border-border px-3 py-1 text-sm"
                :class="
                    each.id === stage?.id
                        ? 'bg-accent text-on-accent'
                        : 'bg-surface text-text'
                "
                :aria-current="each.id === stage?.id ? 'page' : undefined"
            >
                {{ each.sequence }}. {{ each.name }}
                <span v-if="each.done" class="sr-only">{{ $t('(done)') }}</span>
            </Link>
        </nav>

        <p class="text-sm text-text-muted">
            <template v-if="props.desk.startsAt">
                {{
                    $t('Starts :time.', {
                        time: formatDateTime(props.desk.startsAt),
                    })
                }}
            </template>
            <template v-else>{{ $t('No start time set.') }}</template>
            {{
                props.desk.resultSubmissionMode === 'desk_only'
                    ? $t('Results: recorded by the desk only.')
                    : $t('Results: reported by the teams.')
            }}
        </p>

        <InputError :message="deskError" role="alert" />

        <p v-if="stage === null" class="text-sm text-text-muted">
            {{ $t('This competition has no stage to run.') }}
        </p>

        <template v-else>
            <DisputeList
                v-if="!stage.isLeaderboard"
                :disputes="props.desk.disputes"
                :matches="props.desk.matches"
                :powers="props.desk.powers"
                @resolve="(match) => openResult(match, 'resolve')"
            />

            <ServerResultQueue
                v-if="props.desk.serverResults.length > 0"
                :results="props.desk.serverResults"
                :matches="props.desk.matches"
                :can-record="props.desk.powers.recordResults"
            />

            <SeedingPanel
                v-if="
                    !stage.isLeaderboard &&
                    stage.entrySource !== 'previous_stage'
                "
                :stage="stage"
                :field="props.desk.field"
                :can-manage="props.desk.powers.manageSchedule"
            />

            <SwissRoundPanel
                v-if="stage.swiss && stage.generated"
                :stage-id="stage.id"
                :swiss="stage.swiss"
                :can-manage="props.desk.powers.manageSchedule"
            />

            <!-- #819: Resources' seat locator, as on the check-in desk, with both rosters of the chosen match. -->
            <template
                v-for="slot in props.slots"
                :key="`${slot.module}-${slot.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(slot.component)"
                    v-if="
                        seatsMatch !== null &&
                        resolveRegisteredComponent(slot.component)
                    "
                    v-bind="slot.props"
                    :subject-ids="seatsMembers.map((member) => member.userId)"
                    :subject-names="
                        Object.fromEntries(
                            seatsMembers.map((member) => [
                                member.userId,
                                member.displayName,
                            ]),
                        )
                    "
                    :heading="$t('Seats of :team', { team: seatsTitle })"
                />
            </template>

            <MatchBoard
                v-if="stage.generated && props.desk.matches.length > 0"
                :stage-id="stage.id"
                :matches="props.desk.matches"
                :starts-at="props.desk.startsAt"
                :powers="props.desk.powers"
                :grand-prix="stage.grandPrix"
                :seats-available="props.slots.length > 0"
                :seats-match-id="seatsMatch?.id ?? null"
                @result="openResult"
                @schedule="openSchedule"
                @start="start"
                @seats="toggleSeats"
            />

            <VerificationQueue
                v-if="stage.isLeaderboard && props.desk.powers.recordResults"
                :stage="stage"
                :queue="props.desk.queue"
                :field="props.desk.field"
            />

            <button
                v-if="
                    stage.isLeaderboard &&
                    props.desk.powers.manageSchedule &&
                    !stage.closed
                "
                type="button"
                class="self-start rounded-md border border-border px-3 py-1 text-sm text-text hover:bg-subtle"
                @click="
                    router.post(
                        close(stage.id).url,
                        {},
                        { preserveScroll: true },
                    )
                "
            >
                {{ $t('Close leaderboard') }}
            </button>

            <GrandPrixStandings
                v-if="stage.grandPrix"
                :standings="props.desk.standings"
                :grand-prix="stage.grandPrix"
                :stage-id="stage.id"
                :can-decide="props.desk.powers.manageSchedule"
            />
            <StandingsTable
                v-else
                :standings="props.desk.standings"
                :unit="stage.isLeaderboard ? (stage.unit ?? '') : null"
            />
        </template>

        <ResultDialog
            v-model:open="resultOpen"
            :match="selected"
            :mode="resultMode"
            :grand-prix="stage?.grandPrix ?? null"
        />
        <ScheduleMatchDialog
            v-model:open="scheduleOpen"
            :match="selected"
            :starts-at="props.desk.startsAt"
        />
    </div>
</template>
