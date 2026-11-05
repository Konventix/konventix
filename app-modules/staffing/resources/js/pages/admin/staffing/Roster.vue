<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Users, UsersRound } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { show as showEvent } from '@/routes/admin/events';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
import { index as crewIndex } from '@/routes/admin/events/staffing/crew';
import { index as teamsIndex } from '@/routes/admin/events/staffing/teams';
import RosterTimeline from '../../../components/roster/RosterTimeline.vue';
import RosterToolbar from '../../../components/roster/RosterToolbar.vue';
import ShiftEditorDialog from '../../../components/roster/ShiftEditorDialog.vue';
import ShiftRow from '../../../components/roster/ShiftRow.vue';
import { formatShiftStart, groupByDay } from '../../../lib/roster';
import type { RosterFilters, RosterView } from '../../../lib/roster';

type Roster = Konventix.Staffing.Data.RosterData;
type Shift = Konventix.Staffing.Data.RosterShiftData;

/**
 * The roster board of one event (design §4.1): a List / Timeline toggle
 * over one toolbar, the shift panel and every action shared by both views.
 */
const props = defineProps<{
    roster: Roster;
    filters: RosterFilters;
}>();

const VIEW_KEY = 'staffing.roster.view';

/**
 * List by default. The remembered choice is read after mount, not during
 * setup: the server render has no storage, and reading it earlier would
 * hydrate a timeline over list markup.
 */
const view = ref<RosterView>('list');

onMounted(() => {
    try {
        const stored = localStorage.getItem(VIEW_KEY);

        if (stored === 'list' || stored === 'timeline') {
            view.value = stored;
        }
    } catch {
        // Storage blocked (private mode): the default stands.
    }
});

function setView(next: RosterView): void {
    view.value = next;

    try {
        localStorage.setItem(VIEW_KEY, next);
    } catch {
        // Storage blocked: the choice lasts for this page only.
    }
}

const groups = computed(() =>
    groupByDay(props.roster.shifts, props.roster.event.days),
);

const filtered = computed(
    () =>
        props.filters.team !== null ||
        props.filters.day !== null ||
        props.filters.gaps ||
        props.filters.mine,
);

/** `'new'` opens the editor empty; a shift opens it on that shift. */
const editing = ref<Shift | 'new' | null>(null);

/** Only the filters that narrow anything reach the URL; switches as `1`. */
function applyFilters(next: Partial<RosterFilters>): void {
    const merged = { ...props.filters, ...next };
    const query: Record<string, string> = {};

    if (merged.team) {
        query.team = merged.team;
    }

    if (merged.day) {
        query.day = merged.day;
    }

    if (merged.gaps) {
        query.gaps = '1';
    }

    if (merged.mine) {
        query.mine = '1';
    }

    router.get(rosterIndex(props.roster.event.id).url, query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['roster', 'filters'],
    });
}
</script>

<template>
    <Head
        :title="
            $t('Staffing · :event', {
                event: roster.event.name ?? $t('Untitled event'),
            })
        "
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Staffing')"
            :description="
                $t(
                    ':published published shifts · :filled of :required slots filled · :offers open requests',
                    {
                        published: String(roster.summary.publishedShifts),
                        filled: String(roster.summary.filled),
                        required: String(roster.summary.required),
                        offers: String(roster.summary.openOffers),
                    },
                )
            "
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="showEvent(roster.event.id).url">
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    {{ $t('Event') }}
                </Link>
            </Button>
            <Button as-child variant="outline" size="sm">
                <Link :href="crewIndex(roster.event.id).url">
                    <UsersRound class="size-4" aria-hidden="true" />
                    {{ $t('Crew list') }}
                </Link>
            </Button>
            <Button as-child variant="outline" size="sm">
                <Link :href="teamsIndex(roster.event.id).url">
                    <Users class="size-4" aria-hidden="true" />
                    {{ $t('Teams') }}
                </Link>
            </Button>
            <Button
                v-if="roster.can.manageShifts && roster.teams.length > 0"
                size="sm"
                @click="editing = 'new'"
            >
                <Plus class="size-4" aria-hidden="true" />
                {{ $t('New shift') }}
            </Button>
        </AdminPageHeader>

        <p
            v-if="roster.summary.nextShift"
            class="text-sm text-text-muted"
            data-test="roster-next-shift"
        >
            {{
                $t('Your next shift: :title (:team), :time', {
                    title: roster.summary.nextShift.title,
                    team: roster.summary.nextShift.teamName,
                    time: formatShiftStart(
                        roster.summary.nextShift.startsAt,
                        roster.event.timezone,
                    ),
                })
            }}
        </p>

        <RosterToolbar
            :teams="roster.teams"
            :days="roster.event.days"
            :filters="filters"
            :view="view"
            @update:filter="applyFilters"
            @update:view="setView"
        />

        <p
            v-if="roster.teams.length === 0"
            class="text-sm text-text-muted"
            data-test="roster-no-teams"
        >
            {{ $t('This event has no teams yet. Shifts belong to a team.') }}
            <Link
                v-if="roster.can.manageTeams"
                :href="teamsIndex(roster.event.id).url"
                class="underline"
            >
                {{ $t('Create a team') }}
            </Link>
        </p>
        <p
            v-else-if="roster.shifts.length === 0"
            class="text-sm text-text-muted"
            data-test="roster-empty"
        >
            {{
                filtered
                    ? $t('No shift matches these filters.')
                    : $t('No shifts yet.')
            }}
        </p>

        <div
            v-else-if="view === 'list'"
            class="flex flex-col gap-6"
            data-test="roster-list"
        >
            <section
                v-for="group in groups"
                :key="group.key"
                class="flex flex-col gap-2"
            >
                <h2 class="text-base font-semibold">
                    {{ group.label ?? $t('Other') }}
                </h2>
                <ShiftRow
                    v-for="shift in group.shifts"
                    :key="shift.id"
                    :shift="shift"
                    :roster="roster"
                    @edit="editing = $event"
                />
            </section>
        </div>
        <RosterTimeline v-else :roster="roster" @edit="editing = $event" />

        <ShiftEditorDialog
            v-if="roster.can.manageShifts"
            :open="editing !== null"
            :shift="editing === 'new' ? null : editing"
            :roster="roster"
            :shown-day-id="filters.day"
            :shown-team-id="filters.team"
            @update:open="
                (open: boolean) => {
                    if (!open) editing = null;
                }
            "
        />
    </div>
</template>
