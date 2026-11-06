<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { join } from '@/routes/competition/my';
import {
    checkIn as checkInEntry,
    withdraw as withdrawEntry,
} from '@/routes/competition/my/entries';
import { inviteCode, leave as leaveTeam } from '@/routes/competition/my/teams';
import MyPendingConfirmations from '../../../components/public/MyPendingConfirmations.vue';
import MySubmittedResults from '../../../components/public/MySubmittedResults.vue';
import MyTeamEntryRow from '../../../components/public/MyTeamEntryRow.vue';
import MyTeamJoinQr from '../../../components/public/MyTeamJoinQr.vue';
import PersonHandle from '../../../components/public/PersonHandle.vue';
import { usePollWhile } from '../../../components/public/usePollWhile';

/**
 * "My tournaments" (design §10): the teams this person is on, the entries
 * those teams hold, and the four things a participant may do — start a team,
 * share its invite code, leave, and (as captain) withdraw an entry.
 *
 * The invite code is rendered **only for the captain**, because the server
 * only sends it to the captain (§5.2). The template never has the others'
 * codes to leak.
 *
 * `incomplete` is shown as a state to be proud of rather than an error: a
 * roster below the team size still holds its slot, and the organizer will
 * either fill it from the interested list or ask (§5.4). Telling people their
 * entry is "incomplete" without saying that it still counts is how a team
 * signs up twice.
 *
 * **Check-in (§6) appears here only when the captain may actually do it.**
 * The mode decides: `self_service` gives the captain a button inside the
 * window of `checkInOpensMinutesBefore` minutes before the start, `desk`
 * says in words that the orga does it, and `none` says nothing at all
 * because there is nothing to do. The server decides `canCheckIn` and the
 * Action refuses anything this page gets wrong — the button is a
 * convenience, never the rule. When it refuses, the reason is rendered on
 * the entry: `canCheckIn` cannot know whether the whole roster has been
 * through the event door, so a click that is allowed here can still be
 * turned down there, and a button that silently does nothing is the one
 * outcome a participant cannot act on.
 *
 * There is deliberately **no "create a team" form here**. A team is started
 * from the competition you want to enter (§10's competition page), where the
 * event is already known — a form on this page could only ask the person to
 * type an event ULID, which is not a thing anybody has. The endpoint the
 * competition page posts to is `POST /my/tournaments/teams`.
 *
 * Above the teams, the two things that wait on the person (design §10):
 * results the other side reported that their side has not answered — linked
 * to the match page, where confirm, counter-report and dispute live — and
 * their leaderboard scores with the desk's verdict. Polled every 30 s while
 * one of their competitions runs.
 *
 * Copy comes from the catalog (ADR-0068). A teammate is a handle from the
 * server's `ParticipantProfile` read model, never a real name (ADR-0065).
 */
type Entry = Konventix.Competition.Data.MyTeamEntryData;

type Team = Konventix.Competition.Data.MyTeamData;

const props = defineProps<{
    brandId: string;
    teams: Konventix.Competition.Data.MyTeamData[];
    pendingConfirmations: Konventix.Competition.Data.PendingConfirmationData[];
    scoreEntries: Konventix.Competition.Data.MyScoreEntryData[];
    pollSeconds: number | null;
}>();

usePollWhile(() => props.pollSeconds);

/**
 * `canCheckIn` says the mode and the window allow it; it does **not** know
 * whether the whole roster has been through the event door, which only the
 * Action can answer. So the button is offered and the check-in can still
 * refuse — and the controller answers with a field error on `entrant`
 * naming who is still outside. Without this the captain clicks "Check in"
 * and nothing whatsoever happens, which reads as a broken page.
 *
 * Keyed by entry, so the message lands on the entry it belongs to. Same
 * shape as `Join.vue`'s refusal: the server's message, verbatim. A refused
 * withdrawal lands here too.
 */
const refusals = ref<Record<string, string | undefined>>({});

/**
 * Leaving and withdrawing ask first (final review, part 3, I2): back on the
 * team needs the captain to share the code again, and a withdrawn slot may
 * be gone for good once the field fills or signup closes.
 */
const ask = useConfirm();

async function leave(team: Team): Promise<void> {
    if (
        !(await ask({
            title: trans('Leave :team?', { team: team.name }),
            body: team.isCaptain
                ? trans(
                      'This also hands over the captain role. You can only get back on the team with the invite code from the new captain.',
                  )
                : trans(
                      'You can only get back on the team with the invite code from the captain.',
                  ),
            confirmLabel: trans('Leave team'),
            cancelLabel: trans('Cancel'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(leaveTeam(team.id).url, {
        preserveScroll: true,
    });
}

function regenerate(team: Team): void {
    router.post(inviteCode(team.id).url, {}, { preserveScroll: true });
}

async function withdraw(entry: Entry): Promise<void> {
    if (
        !(await ask({
            title: trans('Withdraw from :competition?', {
                competition: entry.competitionName,
            }),
            body: trans(
                'Your slot becomes free. If the field is full or signup has closed by then, you cannot get back in.',
            ),
            confirmLabel: trans('Withdraw entry'),
            cancelLabel: trans('Cancel'),
            destructive: true,
        }))
    ) {
        return;
    }

    refusals.value = { ...refusals.value, [entry.id]: undefined };

    router.delete(withdrawEntry(entry.id).url, {
        preserveScroll: true,
        // The controller answers a refused withdrawal on `entrant`
        // (the competition started meanwhile); it lands on the
        // entry like a refused check-in (final review, part 3, I3).
        onError: (errors) => {
            refusals.value = {
                ...refusals.value,
                [entry.id]: errors.entrant,
            };
        },
    });
}

function checkIn(entry: Entry): void {
    refusals.value = { ...refusals.value, [entry.id]: undefined };

    router.post(
        checkInEntry(entry.id).url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                refusals.value = {
                    ...refusals.value,
                    [entry.id]: errors.entrant,
                };
            },
        },
    );
}
</script>

<template>
    <Head :title="$t('My tournaments')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-6">
        <Heading
            as="h1"
            :title="$t('My tournaments')"
            :description="
                $t('Your teams, their entries and the invite code to share.')
            "
        />

        <p class="text-sm text-text-muted">
            {{ $t('Got a code?') }}
            <Link :href="join().url" class="underline underline-offset-4">{{
                $t('Join here')
            }}</Link
            >.
        </p>

        <MyPendingConfirmations
            v-if="props.pendingConfirmations.length > 0"
            :items="props.pendingConfirmations"
        />

        <MySubmittedResults
            v-if="props.scoreEntries.length > 0"
            :entries="props.scoreEntries"
        />

        <p v-if="props.teams.length === 0" class="text-sm text-text-muted">
            {{
                $t(
                    'You are not on a team yet. Sign up on the tournament page to start one, or join with an invite code.',
                )
            }}
        </p>

        <section
            v-for="team in props.teams"
            :key="team.id"
            class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-lg font-medium text-text">{{ team.name }}</h2>
                <span v-if="team.isCaptain" class="text-xs text-text-muted">{{
                    $t('You are captain')
                }}</span>
            </div>

            <div
                v-if="team.inviteCode"
                class="flex flex-wrap items-center gap-3"
            >
                <span class="text-sm text-text-muted">{{
                    $t('Invite code')
                }}</span>
                <code
                    class="rounded-controls-xs bg-surface px-2 py-1 font-mono tracking-[0.3em] text-text"
                >
                    {{ team.inviteCode }}
                </code>
                <Button variant="outline" size="sm" @click="regenerate(team)">{{
                    $t('Generate a new code')
                }}</Button>
            </div>

            <MyTeamJoinQr :team="team" />

            <ul class="flex flex-col gap-1">
                <li
                    v-for="(member, at) in team.members"
                    :key="at"
                    class="text-sm text-text"
                >
                    <PersonHandle :person="member" />
                    <span v-if="member.isYou" class="text-text-muted"
                        >({{ $t('you') }})</span
                    >
                </li>
            </ul>

            <ul v-if="team.entries.length > 0" class="flex flex-col gap-2">
                <MyTeamEntryRow
                    v-for="entry in team.entries"
                    :key="entry.id"
                    :entry="entry"
                    :team="team"
                    :refusal="refusals[entry.id]"
                    @check-in="checkIn(entry)"
                    @withdraw="withdraw(entry)"
                />
            </ul>

            <p v-else class="text-sm text-text-muted">
                {{ $t('This team is not signed up for any tournament yet.') }}
            </p>

            <div>
                <Button variant="ghost" size="sm" @click="leave(team)">{{
                    $t('Leave team')
                }}</Button>
            </div>
        </section>
    </div>
</template>
