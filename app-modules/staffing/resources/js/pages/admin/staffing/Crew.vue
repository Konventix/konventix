<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Search, UserPlus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useFormField } from '@/composables/useFormField';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
import { update as updateSeats } from '@/routes/admin/events/staffing/crew/seats';
import CrewAddDialog from '../../../components/crew/CrewAddDialog.vue';
import CrewCellDialog from '../../../components/crew/CrewCellDialog.vue';
import CrewMatrix from '../../../components/crew/CrewMatrix.vue';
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
 * Seats (#803): when the event has seating categories each row has a "Seat"
 * select, and the selected rows can be given a seat in one go. The crew ticket
 * stays an entry ticket; the seat is picked later in the ordinary seat picker.
 *
 * With many teams the table scrolls sideways under a pinned name column; the scroll
 * area itself takes focus, so the keyboard reaches every column.
 */
const props = defineProps<{
    event: Konventix.Staffing.Data.RosterEventData;
    teams: Team[];
    members: Row[];
    seatCategories: Konventix.Staffing.Data.CrewSeatCategoryData[];
    canManageCrew: boolean;
    canManageTeams: boolean;
}>();

const filterField = useFormField('filter', { scope: 'crew' });
const filter = ref('');
const adding = ref(false);
const creatingTeam = ref(false);
const editing = ref<{ row: Row; team: Team } | null>(null);
const selected = ref<string[]>([]);
const bulkCategory = ref('');
const bulkBusy = ref(false);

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

function toggle(id: string, checked: boolean): void {
    selected.value = checked
        ? [...new Set([...selected.value, id])]
        : selected.value.filter((entry) => entry !== id);
}

function toggleAll(checked: boolean): void {
    const shown = visible.value.map((row) => row.id);

    selected.value = checked
        ? [...new Set([...selected.value, ...shown])]
        : selected.value.filter((entry) => !shown.includes(entry));
}

/** "Give a seat" for the selection; an empty category takes the seats back. */
function bulkSeat(resourceTypeId: string | null): void {
    if (selected.value.length === 0 || bulkBusy.value) {
        return;
    }

    bulkBusy.value = true;
    router.post(
        updateSeats(props.event.id).url,
        { memberIds: selected.value, resourceTypeId },
        {
            preserveScroll: true,
            onSuccess: () => {
                selected.value = [];
            },
            onFinish: () => {
                bulkBusy.value = false;
            },
        },
    );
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

            <div
                v-if="
                    canManageCrew &&
                    selected.length > 0 &&
                    seatCategories.length > 0
                "
                class="flex flex-wrap items-end gap-3"
                data-test="crew-bulk-seat"
            >
                <div class="grid gap-2">
                    <Label for="crew-bulk-category">
                        {{
                            $tChoice(
                                '{1} Seat for :count selected person|[0,*] Seat for :count selected people',
                                selected.length,
                            )
                        }}
                    </Label>
                    <NativeSelect
                        id="crew-bulk-category"
                        v-model="bulkCategory"
                        class="min-w-48"
                    >
                        <option value="">{{ $t('Choose a category') }}</option>
                        <option
                            v-for="category in seatCategories"
                            :key="category.id"
                            :value="category.id"
                        >
                            {{ category.name }}
                        </option>
                    </NativeSelect>
                </div>
                <Button
                    type="button"
                    size="sm"
                    :disabled="bulkCategory === '' || bulkBusy"
                    data-test="crew-bulk-give"
                    @click="bulkSeat(bulkCategory)"
                >
                    {{ $t('Give a seat') }}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="bulkBusy"
                    data-test="crew-bulk-take"
                    @click="bulkSeat(null)"
                >
                    {{ $t('Take the seat back') }}
                </Button>
            </div>

            <CrewMatrix
                :event-id="event.id"
                :teams="teams"
                :rows="visible"
                :can-manage-crew="canManageCrew"
                :seat-categories="seatCategories"
                :selected="selected"
                @toggle="toggle"
                @toggle-all="toggleAll"
                @edit="(row: Row, team: Team) => (editing = { row, team })"
            />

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
