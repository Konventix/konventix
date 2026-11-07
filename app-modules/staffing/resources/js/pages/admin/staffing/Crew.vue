<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Plus, Search, UserPlus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormField } from '@/composables/useFormField';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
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

            <CrewMatrix
                :event-id="event.id"
                :teams="teams"
                :rows="visible"
                :can-manage-crew="canManageCrew"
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
