<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    formatDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { scheduleRound } from '@/routes/admin/competition-stages';
import { lobbyLetter } from '../../grandprix/grandPrix';
import { matchStateLabel } from '../../public/labels';
import DeskServerPassword from './DeskServerPassword.vue';
import { roundLabel } from './matchLabel';
import type { ResultMode } from './ResultDialog.vue';

/**
 * The drawn bracket, round by round (design §9, D-CMP-21).
 *
 * Each round carries its own "schedule all at": a LAN plays in waves, so one
 * instant for the whole round is the common case and the per-match time is
 * the exception. The first round starts at the competition's `starts_at`
 * unless the desk says otherwise; later rounds start empty, because only the
 * desk knows how long the one before will run (the estimator is #117).
 *
 * A match offers exactly the dialogs the viewer may use on it in its state:
 * record while it is open and undisputed, correct once it is finished,
 * resolve while it is disputed — with `CorrectResults` when a result already
 * stands (§8.4). The server checks all of it again.
 */
type Match = Konventix.Competition.Data.DeskMatchData;

const props = defineProps<{
    stageId: string;
    matches: Match[];
    startsAt: string | null;
    powers: Konventix.Competition.Data.DeskPowersData;
    /** A Grand Prix stage's ruleset: its matches are races with n drivers. */
    grandPrix?: Konventix.Competition.Data.GrandPrixDetailData | null;
    /**
     * #819: the page's `competition.desk.check-in` panels (Resources' seat
     * locator). With one, a row offers "Show seats", and the board renders the
     * locator for the chosen match above its rounds — inside this chunk, so
     * the desk page loads no chunk of its own for it (#653).
     */
    slots?: Konventix.Competition.Data.CompetitionSlotData[];
    /** #819: the match whose seats the page shows, for the toggle's state. */
    seatsMatchId?: string | null;
}>();

const seatSlots = computed(() => props.slots ?? []);
const seatsAvailable = computed(() => seatSlots.value.length > 0);
const seatsMatch = computed(
    () =>
        props.matches.find((match) => match.id === props.seatsMatchId) ?? null,
);
const seatMembers = computed(() =>
    (seatsMatch.value?.sides ?? []).flatMap((side) => side.members),
);
const seatTitle = computed(() =>
    (seatsMatch.value?.sides ?? [])
        .map((side) => side.teamName ?? '—')
        .join(' vs '),
);

const emit = defineEmits<{
    result: [match: Match, mode: ResultMode];
    schedule: [match: Match];
    start: [match: Match];
    seats: [match: Match];
}>();

/**
 * #816: a game server, not the desk, sets this match live. Without a time,
 * "start" times it for now and GameOps takes it from there (`StartMatch`), so
 * the button says so and the row tells the desk to set a time instead.
 */
function timesOnStart(match: Match): boolean {
    return (
        match.runsOnServer &&
        match.scheduledAt === null &&
        (match.state === 'pending' || match.state === 'scheduled') &&
        match.sides.filter((side) => side.entrantId !== null).length >= 2
    );
}

/**
 * #818: the way to the match's GameOps session on every match a server runs
 * once GameOps knows it (a time set, or under way), unless the badge already
 * leads there.
 */
function gameOpsLink(match: Match): boolean {
    return (
        match.gameOpsUrl !== null &&
        match.sessionUrl === null &&
        (match.scheduledAt !== null || match.state !== 'pending')
    );
}

/**
 * GameOps' badge (board design §8.4 point 3): a failure, an unresponsive
 * server or a match past its time with no server yet (C4), in the desk's
 * words, linking to the GameOps session (`sessionUrl`). `live` and no GameOps
 * at all show nothing.
 */
function sessionBadge(match: Match): string | null {
    const labels: Record<string, string> = {
        no_server: trans('No server yet'),
        unhealthy: trans('Server not responding'),
        provisioning_failed: trans('No game server'),
        configure_failed: trans('Server setup failed'),
        missing_game_accounts: trans('Steam accounts missing'),
        lease_expired: trans('Server time ran out'),
        server_lost: trans('Game server lost'),
        handler_lost: trans('Match tracker stopped'),
    };

    return match.sessionState ? (labels[match.sessionState] ?? null) : null;
}

// local-type: the rounds the board groups the matches into, built here for rendering; not a backend shape.
type Round = {
    key: string;
    bracket: string | null;
    round: number;
    matches: Match[];
};

const rounds = computed((): Round[] => {
    const byKey = new Map<string, Round>();

    for (const match of props.matches) {
        const key = `${match.bracket ?? ''}|${match.round}`;

        if (!byKey.has(key)) {
            byKey.set(key, {
                key,
                bracket: match.bracket,
                round: match.round,
                matches: [],
            });
        }

        byKey.get(key)!.matches.push(match);
    }

    return [...byKey.values()];
});

const roundTimes = ref<Record<string, string>>({});

function roundTime(round: Round, index: number): string {
    return (
        roundTimes.value[round.key] ??
        (index === 0 ? toLocalDateTimeInput(props.startsAt) : '')
    );
}

function scheduleAll(round: Round, index: number): void {
    router.post(
        scheduleRound(props.stageId).url,
        {
            bracket: round.bracket,
            round: round.round,
            scheduledAt: toInstant(roundTime(round, index)),
        },
        { preserveScroll: true },
    );
}

/**
 * Recordable once no side is still to come. A slot nothing will ever fill is
 * a bye, and the match is settled by giving the lone side the win — the same
 * rule the server enforces (`guardEverySideHasArrived`).
 */
function playable(match: Match): boolean {
    return (
        match.sides.some((side) => side.entrantId !== null) &&
        !match.sides.some((side) => side.awaiting) &&
        (match.state === 'pending' ||
            match.state === 'scheduled' ||
            match.state === 'live')
    );
}

function canResolve(match: Match): boolean {
    return match.state === 'finished'
        ? props.powers.correctResults
        : props.powers.recordResults;
}
</script>

<template>
    <section class="flex flex-col gap-6" aria-labelledby="desk-bracket">
        <h2 id="desk-bracket" class="text-lg font-medium text-text">
            {{ $t('Matches') }}
        </h2>

        <!-- #819: Resources' seat locator, as on the check-in desk, with both rosters of the chosen match. -->
        <template
            v-for="slot in seatSlots"
            :key="`${slot.module}-${slot.component}`"
        >
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="
                    seatsMatch !== null &&
                    resolveRegisteredComponent(slot.component)
                "
                v-bind="slot.props"
                :subject-ids="seatMembers.map((member) => member.userId)"
                :subject-names="
                    Object.fromEntries(
                        seatMembers.map((member) => [
                            member.userId,
                            member.displayName,
                        ]),
                    )
                "
                :heading="$t('Seats of :team', { team: seatTitle })"
            />
        </template>

        <div
            v-for="(round, index) in rounds"
            :key="round.key"
            class="flex flex-col gap-3 rounded-xl border border-border bg-surface-raised p-4"
        >
            <div class="flex flex-wrap items-end justify-between gap-3">
                <h3 class="font-medium text-text">
                    {{
                        props.grandPrix
                            ? $t('Race :round', { round: String(round.round) })
                            : roundLabel(round.bracket, round.round)
                    }}
                </h3>

                <form
                    v-if="props.powers.manageSchedule"
                    class="flex flex-wrap items-end gap-2"
                    @submit.prevent="scheduleAll(round, index)"
                >
                    <DateTimeField
                        :id="`desk-round-${round.key}`"
                        :model-value="roundTime(round, index)"
                        :label="$t('Schedule all at')"
                        @update:model-value="
                            (value: string) => (roundTimes[round.key] = value)
                        "
                    />
                    <Button
                        type="submit"
                        size="sm"
                        variant="outline"
                        :disabled="roundTime(round, index) === ''"
                    >
                        {{ $t('Schedule round') }}
                    </Button>
                </form>
            </div>

            <ul class="flex flex-col divide-y divide-border">
                <li
                    v-for="match in round.matches"
                    :key="match.id"
                    :data-match-id="match.id"
                    class="flex flex-wrap items-center justify-between gap-3 py-2"
                >
                    <div class="flex min-w-0 flex-col gap-1">
                        <span class="text-sm text-text-muted">
                            {{
                                props.grandPrix
                                    ? $t('Lobby :name', {
                                          name: lobbyLetter(match.position),
                                      })
                                    : $t('Match :position', {
                                          position: String(match.position),
                                      })
                            }}
                            <template v-if="match.scheduledAt">
                                · {{ formatDateTime(match.scheduledAt) }}
                            </template>
                        </span>
                        <span class="text-sm text-text">
                            <template
                                v-for="(side, sideIndex) in match.sides"
                                :key="side.position"
                            >
                                <template v-if="sideIndex > 0">
                                    {{ props.grandPrix ? '·' : $t('vs') }}
                                </template>
                                <span
                                    :class="side.winner ? 'font-semibold' : ''"
                                >
                                    {{
                                        side.teamName ??
                                        (side.awaiting ? $t('TBD') : $t('Bye'))
                                    }}
                                    <template v-if="side.score !== null">
                                        ({{ side.score }})
                                    </template>
                                </span>
                            </template>
                        </span>
                        <DeskServerPassword
                            v-if="match.serverPassword"
                            :password="match.serverPassword"
                        />
                        <p
                            v-if="timesOnStart(match)"
                            class="text-xs text-text-muted"
                            data-test="game-server-start-hint"
                        >
                            {{
                                $t(
                                    'Runs on a game server: set a time (or time the round). The server starts the match by itself.',
                                )
                            }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <Badge v-if="match.disputed" variant="destructive">
                            {{ $t('Disputed') }}
                        </Badge>
                        <Badge v-else variant="outline">{{
                            matchStateLabel(match.state)
                        }}</Badge>
                        <component
                            :is="match.sessionUrl ? Link : 'span'"
                            v-if="sessionBadge(match)"
                            :href="match.sessionUrl ?? undefined"
                            data-test="session-badge"
                        >
                            <Badge
                                :variant="
                                    match.sessionState === 'unhealthy'
                                        ? 'outline'
                                        : 'destructive'
                                "
                            >
                                {{ sessionBadge(match) }}
                            </Badge>
                        </component>

                        <Button
                            v-if="
                                seatsAvailable &&
                                match.sides.some(
                                    (side) => side.members.length > 0,
                                )
                            "
                            size="sm"
                            variant="ghost"
                            :aria-pressed="props.seatsMatchId === match.id"
                            :aria-label="
                                $t('Show seats of :team', {
                                    team: match.sides
                                        .map((side) => side.teamName ?? '—')
                                        .join(' vs '),
                                })
                            "
                            data-test="match-show-seats"
                            @click="emit('seats', match)"
                        >
                            {{ $t('Show seats') }}
                        </Button>
                        <Link
                            v-if="gameOpsLink(match)"
                            :href="match.gameOpsUrl ?? ''"
                            class="text-sm text-text-muted underline underline-offset-4 hover:text-text"
                            data-test="game-ops-session-link"
                        >
                            {{ $t('GameOps session') }}
                        </Link>
                        <Button
                            v-if="
                                props.powers.manageSchedule &&
                                (match.state === 'pending' ||
                                    match.state === 'scheduled')
                            "
                            size="sm"
                            variant="ghost"
                            @click="emit('schedule', match)"
                        >
                            {{ $t('Set time') }}
                        </Button>
                        <Button
                            v-if="
                                props.powers.manageSchedule &&
                                (match.state === 'pending' ||
                                    match.state === 'scheduled') &&
                                match.sides.filter(
                                    (side) => side.entrantId !== null,
                                ).length >= 2 &&
                                !match.sides.some((side) => side.awaiting) &&
                                !match.disputed
                            "
                            size="sm"
                            variant="outline"
                            data-test="match-start"
                            @click="emit('start', match)"
                        >
                            {{
                                timesOnStart(match)
                                    ? $t('Time it now')
                                    : $t('Start')
                            }}
                        </Button>
                        <Button
                            v-if="match.disputed && canResolve(match)"
                            size="sm"
                            @click="emit('result', match, 'resolve')"
                        >
                            {{ $t('Resolve') }}
                        </Button>
                        <Button
                            v-else-if="
                                props.powers.recordResults && playable(match)
                            "
                            size="sm"
                            @click="emit('result', match, 'record')"
                        >
                            {{ $t('Record') }}
                        </Button>
                        <Button
                            v-else-if="
                                props.powers.correctResults &&
                                match.state === 'finished'
                            "
                            size="sm"
                            variant="outline"
                            @click="emit('result', match, 'correct')"
                        >
                            {{ $t('Correct') }}
                        </Button>
                    </div>
                </li>
            </ul>
        </div>
    </section>
</template>
