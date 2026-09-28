<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useFormField } from '@/composables/useFormField';
import { dayLabel } from '../../lib/roster';
import type { RosterFilters, RosterView } from '../../lib/roster';

/**
 * The roster's shared toolbar (design §4.1): team and day, Gaps only, Mine,
 * and the List / Timeline toggle. A `team` or `day` the event does not have
 * (a stale link) is not an active filter — the server ignores it too — so
 * the select shows "All" and the reset link stays hidden.
 */
const props = defineProps<{
    teams: Konventix.Staffing.Data.RosterTeamData[];
    days: Konventix.Staffing.Data.RosterDayData[];
    filters: RosterFilters;
    view: RosterView;
}>();

const emit = defineEmits<{
    'update:filter': [Partial<RosterFilters>];
    'update:view': [RosterView];
}>();

const teamField = useFormField('team', { scope: 'roster-filter' });
const dayField = useFormField('day', { scope: 'roster-filter' });
const gapsField = useFormField('gaps', { scope: 'roster-filter' });
const mineField = useFormField('mine', { scope: 'roster-filter' });

const team = computed(() =>
    props.teams.some((t) => t.id === props.filters.team)
        ? props.filters.team
        : null,
);
const day = computed(() =>
    props.days.some((d) => d.dayId === props.filters.day)
        ? props.filters.day
        : null,
);

const anyActive = computed(
    () =>
        team.value !== null ||
        day.value !== null ||
        props.filters.gaps ||
        props.filters.mine,
);

function selected(event: Event): string | null {
    const value = (event.target as HTMLSelectElement).value;

    return value === '' ? null : value;
}

function checked(event: Event): boolean {
    return (event.target as HTMLInputElement).checked;
}

const selectClass =
    'h-9 rounded-md border border-border bg-surface px-3 text-sm';
</script>

<template>
    <div
        class="flex flex-wrap items-end gap-4"
        role="group"
        :aria-label="$t('Roster filters')"
    >
        <div class="grid gap-1">
            <Label :for="teamField.id">{{ $t('Team') }}</Label>
            <select
                v-bind="teamField.inputAttrs()"
                :class="selectClass"
                :value="team ?? ''"
                @change="emit('update:filter', { team: selected($event) })"
            >
                <option value="">{{ $t('All teams') }}</option>
                <option v-for="t in teams" :key="t.id" :value="t.id">
                    {{ t.name }}
                </option>
            </select>
        </div>
        <div class="grid gap-1">
            <Label :for="dayField.id">{{ $t('Day') }}</Label>
            <select
                v-bind="dayField.inputAttrs()"
                :class="selectClass"
                :value="day ?? ''"
                @change="emit('update:filter', { day: selected($event) })"
            >
                <option value="">{{ $t('All days') }}</option>
                <option v-for="d in days" :key="d.dayId" :value="d.dayId">
                    {{ dayLabel(d) }}
                </option>
            </select>
        </div>
        <label :for="gapsField.id" class="flex h-9 items-center gap-2 text-sm">
            <input
                v-bind="gapsField.inputAttrs()"
                type="checkbox"
                :checked="filters.gaps"
                @change="emit('update:filter', { gaps: checked($event) })"
            />
            {{ $t('Gaps only') }}
        </label>
        <label :for="mineField.id" class="flex h-9 items-center gap-2 text-sm">
            <input
                v-bind="mineField.inputAttrs()"
                type="checkbox"
                :checked="filters.mine"
                @change="emit('update:filter', { mine: checked($event) })"
            />
            {{ $t('Mine') }}
        </label>
        <Button
            v-if="anyActive"
            type="button"
            variant="link"
            size="sm"
            @click="
                emit('update:filter', {
                    team: null,
                    day: null,
                    gaps: false,
                    mine: false,
                })
            "
        >
            {{ $t('Reset filters') }}
        </Button>

        <div
            class="ml-auto flex rounded-md border border-border p-0.5"
            role="group"
            :aria-label="$t('View')"
        >
            <Button
                type="button"
                size="sm"
                :variant="view === 'list' ? 'secondary' : 'ghost'"
                :aria-pressed="view === 'list'"
                @click="emit('update:view', 'list')"
            >
                {{ $t('List') }}
            </Button>
            <Button
                type="button"
                size="sm"
                :variant="view === 'timeline' ? 'secondary' : 'ghost'"
                :aria-pressed="view === 'timeline'"
                @click="emit('update:view', 'timeline')"
            >
                {{ $t('Timeline') }}
            </Button>
        </div>
    </div>
</template>
