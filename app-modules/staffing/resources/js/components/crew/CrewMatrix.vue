<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useConfirm } from '@/composables/useConfirm';
import { destroy } from '@/routes/admin/events/staffing/crew';
import { update as updateSeat } from '@/routes/admin/events/staffing/crew/seat';

type Row = Konventix.Staffing.Data.CrewRowData;
type Team = Konventix.Staffing.Data.RosterTeamData;
type Category = Konventix.Staffing.Data.CrewSeatCategoryData;
/**
 * The crew as a matrix: a row per person, a column per team, and in each cell
 * what the person does there. A cell opens the page's cell dialog.
 *
 * With seating categories (#803) there is a "Seat" column too: a select per
 * person (none, or a category of the event), and a checkbox column whose
 * selection the page's bulk action works on. The column shows when the event
 * has categories, or when somebody still has a seat in one that is gone.
 */
const props = defineProps<{
    eventId: string;
    teams: Team[];
    rows: Row[];
    canManageCrew: boolean;
    seatCategories: Category[];
    selected: string[];
}>();

const emit = defineEmits<{
    edit: [row: Row, team: Team];
    toggle: [id: string, checked: boolean];
    toggleAll: [checked: boolean];
}>();

const showSeats = computed(
    () =>
        props.seatCategories.length > 0 ||
        props.rows.some((row) => row.seatResourceTypeId !== null),
);
const selecting = computed(() => props.canManageCrew && showSeats.value);
const allSelected = computed(
    () =>
        props.rows.length > 0 &&
        props.rows.every((row) => props.selected.includes(row.id)),
);

function categoryName(id: string | null): string {
    if (id === null) {
        return trans('No seat');
    }

    return (
        props.seatCategories.find((category) => category.id === id)?.name ??
        trans('Category removed')
    );
}

function changeSeat(row: Row, value: unknown): void {
    const resourceTypeId =
        value === '' || value === null ? null : String(value);

    router.put(
        updateSeat({ event: props.eventId, member: row.id }).url,
        { resourceTypeId },
        { preserveScroll: true },
    );
}

const ask = useConfirm();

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

    router.delete(destroy({ event: props.eventId, member: row.id }).url, {
        preserveScroll: true,
    });
}
</script>

<template>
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
                    <TableHead v-if="selecting" class="w-10">
                        <Checkbox
                            :model-value="allSelected"
                            :aria-label="$t('Select everyone shown')"
                            data-test="crew-select-all"
                            @update:model-value="
                                (checked: boolean | 'indeterminate') =>
                                    emit('toggleAll', checked === true)
                            "
                        />
                    </TableHead>
                    <TableHead>{{ $t('Person') }}</TableHead>
                    <TableHead v-if="showSeats" class="min-w-40">
                        {{ $t('Crew seat') }}
                    </TableHead>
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
                <TableRow v-for="row in rows" :key="row.id">
                    <TableCell v-if="selecting">
                        <Checkbox
                            :model-value="selected.includes(row.id)"
                            :aria-label="
                                $t('Select :name', { name: row.displayName })
                            "
                            :data-test="`crew-select-${row.id}`"
                            @update:model-value="
                                (checked: boolean | 'indeterminate') =>
                                    emit('toggle', row.id, checked === true)
                            "
                        />
                    </TableCell>
                    <th
                        scope="row"
                        class="p-3 text-left align-middle font-normal whitespace-nowrap"
                    >
                        <span class="font-medium">
                            {{ row.displayName || $t('Unnamed member') }}
                        </span>
                        <span v-if="row.username" class="ml-1 text-text-muted">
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
                    <TableCell v-if="showSeats">
                        <NativeSelect
                            v-if="canManageCrew"
                            :model-value="row.seatResourceTypeId ?? ''"
                            :aria-label="
                                $t('Seat of :name', { name: row.displayName })
                            "
                            :data-test="`crew-seat-${row.id}`"
                            @update:model-value="
                                (value: unknown) => changeSeat(row, value)
                            "
                        >
                            <option value="">{{ $t('No seat') }}</option>
                            <option
                                v-for="category in seatCategories"
                                :key="category.id"
                                :value="category.id"
                            >
                                {{ category.name }}
                            </option>
                            <option
                                v-if="
                                    row.seatResourceTypeId !== null &&
                                    !seatCategories.some(
                                        (category) =>
                                            category.id ===
                                            row.seatResourceTypeId,
                                    )
                                "
                                :value="row.seatResourceTypeId"
                            >
                                {{ $t('Category removed') }}
                            </option>
                        </NativeSelect>
                        <span v-else>{{
                            categoryName(row.seatResourceTypeId)
                        }}</span>
                    </TableCell>
                    <TableCell v-for="team in teams" :key="team.id">
                        <button
                            type="button"
                            class="inline-flex min-h-8 min-w-24 items-center rounded-controls px-2 text-left hover:bg-surface-raised focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            :aria-label="cellLabel(row, team)"
                            :data-test="`crew-cell-${row.id}-${team.id}`"
                            @click="emit('edit', row, team)"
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
</template>
