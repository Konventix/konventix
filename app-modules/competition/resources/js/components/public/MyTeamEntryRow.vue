<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatEventDateTime } from './eventTime';

/**
 * One entry of a team: its state, the check-in hint or button, the captain's
 * withdraw button and the server's refusal. The page owns the requests; this
 * only shows and emits.
 */
defineProps<{
    entry: Konventix.Competition.Data.MyTeamEntryData;
    team: Konventix.Competition.Data.MyTeamData;
    refusal: string | undefined;
}>();

defineEmits<{
    checkIn: [];
    withdraw: [];
}>();

type Entry = Konventix.Competition.Data.MyTeamEntryData;

type Team = Konventix.Competition.Data.MyTeamData;

function stateLabel(state: string): string {
    const labels: Record<string, string> = {
        incomplete: trans('Not complete yet'),
        registered: trans('Signed up'),
        checked_in: trans('Checked in'),
        withdrawn: trans('Withdrawn'),
        disqualified: trans('Disqualified'),
    };

    return labels[state] ?? state;
}

function stateClass(state: string): string {
    if (state === 'registered' || state === 'checked_in') {
        return 'text-success';
    }

    if (state === 'incomplete') {
        return 'text-warning';
    }

    return 'text-text-muted';
}

/**
 * What to say about check-in when there is no button: the window has not
 * opened yet, the desk does it, or the team is already in. An empty string
 * means there is nothing worth saying. The opening time is on the event's
 * wall clock (ADR-0027), which is why the team, whose event it is, comes too.
 */
function checkInHint(entry: Entry, team: Team): string {
    if (entry.state === 'checked_in') {
        return trans('Your team is checked in.');
    }

    if (entry.checkInMode === 'desk') {
        return trans('The organizers check you in at the tournament desk.');
    }

    if (entry.checkInMode === 'self_service' && !entry.canCheckIn) {
        return entry.checkInOpensAt
            ? trans('Check-in from :time.', {
                  time: formatEventDateTime(
                      entry.checkInOpensAt,
                      team.eventTimezone,
                  ),
              })
            : trans(
                  'Check-in opens once the organizers have set a start time.',
              );
    }

    return '';
}

function canWithdraw(entry: Entry): boolean {
    return (
        (entry.state === 'incomplete' ||
            entry.state === 'registered' ||
            entry.state === 'checked_in') &&
        entry.competitionStatus !== 'running' &&
        entry.competitionStatus !== 'finished' &&
        entry.competitionStatus !== 'cancelled'
    );
}
</script>

<template>
    <li
        v-for="entry in team.entries"
        :key="entry.id"
        class="flex flex-wrap items-center justify-between gap-2 rounded-surfaces-panel edge-surfaces border-border px-3 py-2"
    >
        <div class="flex min-w-0 flex-col">
            <span class="truncate text-sm text-text">{{
                entry.competitionName
            }}</span>
            <span class="text-xs" :class="stateClass(entry.state)">
                {{ stateLabel(entry.state) }}
                <template v-if="entry.withdrawalLabel">
                    — {{ entry.withdrawalLabel }}</template
                >
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span
                v-if="checkInHint(entry, team)"
                class="text-xs text-text-muted"
            >
                {{ checkInHint(entry, team) }}
            </span>

            <Button
                v-if="entry.canCheckIn"
                size="sm"
                @click="$emit('checkIn')"
                >{{ $t('Check in') }}</Button
            >

            <Button
                v-if="team.isCaptain && canWithdraw(entry)"
                variant="outline"
                size="sm"
                @click="$emit('withdraw')"
            >
                {{ $t('Withdraw entry') }}
            </Button>
        </div>

        <InputError class="w-full" role="alert" :message="refusal" />
    </li>
</template>
