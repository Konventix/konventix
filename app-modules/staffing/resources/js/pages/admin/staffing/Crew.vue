<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Search, UserPlus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useConfirm } from '@/composables/useConfirm';
import { useFormField } from '@/composables/useFormField';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
import { destroy } from '@/routes/admin/events/staffing/crew';
import CrewAddDialog from '../../../components/crew/CrewAddDialog.vue';
import CrewCellDialog from '../../../components/crew/CrewCellDialog.vue';
import TeamEditorDialog from '../../../components/teams/TeamEditorDialog.vue';

type Row = Konventix.Staffing.Data.CrewRowData;
type Team = Konventix.Staffing.Data.RosterTeamData;

/**
 * The crew list of one event as a matrix (#661): a row per person, a column
 * per team, and in the cell what the person does there, as free text. An empty
 * cell means "not in this team". Everyone on the list has entry to the whole
 * event; people who are crew through shifts show up as well and are marked.
 *
 * Teams are optional: an event without any shows the list alone, and a team
 * can be created right here. With many people the filter narrows the rows, with
 * many teams the table scrolls sideways under a pinned name column; the scroll
 * area itself takes focus, so the keyboard reaches every column.
 */
const props = defineProps<{
    event: Konventix.Staffing.Data.RosterEventData;
    teams: Team[];
    members: Row[];
    canManageCrew: boolean;
    canManageTeams: boolean;
}>();

const ask = useConfirm();
const filterField = useFormField('filter', { scope: 'crew' });
const filter = ref('');
const adding = ref(false);
const creatingTeam = ref(false);
const editing = ref<{ row: Row; team: Team } | null>(null);

const visible = computed(() => {
    const term = filter.value.trim().toLowerCase();

    return term === ''
        ? props.members
        : props.members.filter((row) =>
              `${row.displayName} ${row.username ?? ''}`
                  .toLowerCase()
                  .includes(term),
          );
});

function cellOf(row: Row, team: Team) {
    return row.cells.find((cell) => cell.teamId === team.id) ?? null;
}

/** What a screen reader hears on a cell button: person, team, state. */
function cellLabel(row: Row, team: Team): string {
    const cell = cellOf(row, team);

    if (cell === null) {
        return trans(':person, :team: not in the team', {
            person: row.displayName,
            team: team.name,
        });
    }

    return trans(':person, :team: :function', {
        person: row.displayName,
        team: team.name,
        function: cell.function ?? trans('in the team, no function'),
    });
}

async function askRemove(row: Row): Promise<void> {
    if (
        !(await ask({
            title: trans('Remove :name from the crew?', {
                name: row.displayName,
            }),
            body:
                row.shiftCount > 0
                    ? trans(
                          'Their crew ticket is revoked, also if they are checked in. They hold :count shifts of this event; those are released.',
                          { count: String(row.shiftCount) },
                      )
                    : trans(
                          'Their crew ticket is revoked, also if they are checked in.',
                      ),
            confirmLabel: trans('Remove from the crew'),
            cancelLabel: trans('Keep'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.delete(destroy({ event: props.event.id, member: row.id }).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head
        :title="
            $t('Crew list · :event', {
                event: event.name ?? $t('Untitled event'),
            })
        "
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Crew list')"
            :description="
                $t(
                    ':event · everyone on this list has entry to the whole event',
                    { event: event.name ?? $t('Untitled event') },
                )
            "
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="rosterIndex(event.id).url">
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    {{ $t('Roster') }}
                </Link>
            </Button>
            <Button
                v-if="canManageTeams"
                type="button"
                variant="outline"
                size="sm"
                @click="creatingTeam = true"
            >
                <Plus class="size-4" aria-hidden="true" />
                {{ $t('New team') }}
            </Button>
            <Button
                v-if="canManageCrew"
                type="button"
                size="sm"
                @click="adding = true"
            >
                <UserPlus class="size-4" aria-hidden="true" />
                {{ $t('Add to the crew') }}
            </Button>
        </AdminPageHeader>

        <p
            v-if="members.length === 0"
            class="text-sm text-text-muted"
            data-test="crew-empty"
        >
            {{
                $t(
                    'Nobody is on the crew yet. Add people here, or put them on a shift. Teams are optional.',
                )
            }}
        </p>

        <template v-else>
            <div v-if="members.length > 8" class="grid max-w-sm gap-2">
                <Label :for="filterField.id">{{ $t('Find a person') }}</Label>
                <div class="relative">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-text-muted"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="filter"
                        v-bind="filterField.inputAttrs(undefined)"
                        type="search"
                        class="pl-9"
                        autocomplete="off"
                    />
                </div>
            </div>

            <p role="status" class="text-sm text-text-muted">
                {{
                    $tChoice(
                        '{1} :count person on the crew|[0,*] :count people on the crew',
                        members.length,
                    )
                }}
                <template v-if="visible.length !== members.length">
                    ·
                    {{ $t(':count shown', { count: String(visible.length) }) }}
                </template>
            </p>

            <!-- A scroll area is a tab stop: without it a keyboard user cannot
                 reach the columns past the screen. -->
            <div
                role="region"
                tabindex="0"
                :aria-label="$t('Crew by team')"
                class="rounded-surfaces focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <Table sticky-first data-test="crew-matrix">
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ $t('Person') }}</TableHead>
                            <TableHead
                                v-for="team in teams"
                                :key="team.id"
                                class="min-w-32"
                            >
                                <span class="text-text">{{ team.name }}</span>
                                <span class="ml-1 text-xs tabular-nums">
                                    {{ team.crewCount }}
                                </span>
                                <Badge
                                    v-if="team.area"
                                    as="span"
                                    variant="outline"
                                    class="ml-2"
                                >
                                    {{ team.area }}
                                </Badge>
                            </TableHead>
                            <TableHead v-if="canManageCrew" align="right">
                                <span class="sr-only">{{ $t('Actions') }}</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="row in visible" :key="row.id">
                            <th
                                scope="row"
                                class="p-3 text-left align-middle font-normal whitespace-nowrap"
                            >
                                <span class="font-medium">
                                    {{
                                        row.displayName || $t('Unnamed member')
                                    }}
                                </span>
                                <span
                                    v-if="row.username"
                                    class="ml-1 text-text-muted"
                                >
                                    @{{ row.username }}
                                </span>
                                <span
                                    v-if="!row.addedManually"
                                    class="block text-xs text-text-muted"
                                >
                                    {{
                                        $tChoice(
                                            '{1} through :count shift|[0,*] through :count shifts',
                                            row.shiftCount,
                                        )
                                    }}
                                </span>
                            </th>
                            <TableCell v-for="team in teams" :key="team.id">
                                <button
                                    type="button"
                                    class="inline-flex min-h-8 min-w-24 items-center rounded-controls px-2 text-left hover:bg-surface-raised focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    :aria-label="cellLabel(row, team)"
                                    :data-test="`crew-cell-${row.id}-${team.id}`"
                                    @click="editing = { row, team }"
                                >
                                    <template v-if="cellOf(row, team)">
                                        <span
                                            v-if="cellOf(row, team)?.function"
                                            class="text-text"
                                        >
                                            {{ cellOf(row, team)?.function }}
                                        </span>
                                        <span v-else class="text-text-muted">
                                            {{ $t('In the team') }}
                                        </span>
                                    </template>
                                    <span
                                        v-else
                                        class="text-text-muted"
                                        aria-hidden="true"
                                        >–</span
                                    >
                                </button>
                            </TableCell>
                            <TableCell v-if="canManageCrew" align="right">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    :aria-label="
                                        $t('Remove :name from the crew', {
                                            name: row.displayName,
                                        })
                                    "
                                    @click="askRemove(row)"
                                >
                                    {{ $t('Remove') }}
                                </Button>
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>

            <p
                v-if="teams.length === 0"
                class="text-sm text-text-muted"
                data-test="crew-no-teams"
            >
                {{
                    $t(
                        'This event has no teams. That is fine; create one when you want to say who does what where.',
                    )
                }}
            </p>
        </template>

        <CrewAddDialog
            v-if="canManageCrew"
            :open="adding"
            :event-id="event.id"
            :listed="members.map((row) => row.userId)"
            @update:open="(open: boolean) => (adding = open)"
        />
        <CrewCellDialog
            :open="editing !== null"
            :event-id="event.id"
            :row="editing?.row ?? null"
            :team="editing?.team ?? null"
            :can-manage="canManageCrew"
            @update:open="
                (open: boolean) => {
                    if (!open) editing = null;
                }
            "
        />
        <TeamEditorDialog
            v-if="canManageTeams"
            :open="creatingTeam"
            :team="null"
            :event-id="event.id"
            @update:open="(open: boolean) => (creatingTeam = open)"
        />
    </div>
</template>
