<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFormField } from '@/composables/useFormField';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
import { destroy } from '@/routes/admin/events/staffing/teams';
import ConfirmDialog from '../../../components/roster/ConfirmDialog.vue';
import TeamEditorDialog from '../../../components/teams/TeamEditorDialog.vue';

type Team = Konventix.Staffing.Data.RosterTeamData;

/**
 * The teams of one event (design §4.4): name, area tag, whether sign-ups
 * need approval, and how many shifts each has. Create and edit in a dialog;
 * delete only a team without shifts — otherwise the button is disabled and
 * says why.
 */
const props = defineProps<{
    event: Konventix.Staffing.Data.RosterEventData;
    teams: Team[];
    canManageTeams: boolean;
}>();

const page = usePage();
const deleteField = useFormField('team', { scope: 'teams' });

/** `'new'` opens the dialog empty. */
const editing = ref<Team | 'new' | null>(null);
const deleting = ref<Team | null>(null);
const confirmingDelete = ref(false);

const deleteError = computed(
    () => (page.props.errors as Record<string, string | undefined>).team,
);

/** Why a team with shifts cannot be deleted, read with its disabled button. */
function blockedHintId(team: Team): string {
    return useFormField('delete', { scope: team.id, hint: true }).hintId;
}

function askDelete(team: Team): void {
    deleting.value = team;
    confirmingDelete.value = true;
}

function remove(): void {
    if (deleting.value === null) {
        return;
    }

    router.delete(
        destroy({ event: props.event.id, team: deleting.value.id }).url,
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head
        :title="
            $t('Teams · :event', {
                event: event.name ?? $t('Untitled event'),
            })
        "
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Teams')"
            :description="event.name ?? $t('Untitled event')"
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="rosterIndex(event.id).url">
                    <ArrowLeft class="size-4" aria-hidden="true" />
                    {{ $t('Roster') }}
                </Link>
            </Button>
            <Button v-if="canManageTeams" size="sm" @click="editing = 'new'">
                <Plus class="size-4" aria-hidden="true" />
                {{ $t('New team') }}
            </Button>
        </AdminPageHeader>

        <div aria-live="polite">
            <InputError :id="deleteField.errorId" :message="deleteError" />
        </div>

        <p
            v-if="teams.length === 0"
            class="text-sm text-text-muted"
            data-test="staffing-teams-empty"
        >
            {{ $t('No teams yet.') }}
        </p>

        <ul
            v-else
            class="flex flex-col divide-y divide-border rounded-lg border border-border bg-surface"
            data-test="staffing-teams"
        >
            <li
                v-for="team in teams"
                :key="team.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
            >
                <span class="min-w-0 flex-1">
                    <span class="font-medium">{{ team.name }}</span>
                    <Badge
                        v-if="team.area"
                        as="span"
                        variant="outline"
                        class="ml-2"
                    >
                        {{ team.area }}
                    </Badge>
                </span>
                <span class="text-sm text-text-muted">
                    {{
                        team.requiresApproval
                            ? $t('Sign-ups need approval')
                            : $t('Open sign-up')
                    }}
                </span>
                <span class="text-sm tabular-nums">
                    {{
                        $tChoice(
                            '{1} :count shift|[0,*] :count shifts',
                            team.shiftCount,
                        )
                    }}
                </span>
                <template v-if="canManageTeams">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="editing = team"
                    >
                        {{ $t('Edit') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :disabled="team.shiftCount > 0"
                        :aria-describedby="
                            team.shiftCount > 0
                                ? blockedHintId(team)
                                : deleteField.describedBy(deleteError)
                        "
                        @click="askDelete(team)"
                    >
                        {{ $t('Delete') }}
                    </Button>
                    <span
                        v-if="team.shiftCount > 0"
                        :id="blockedHintId(team)"
                        class="w-full text-xs text-text-muted sm:w-auto"
                    >
                        {{ $t("Delete the team's shifts first.") }}
                    </span>
                </template>
            </li>
        </ul>

        <TeamEditorDialog
            v-if="canManageTeams"
            :open="editing !== null"
            :team="editing === 'new' ? null : editing"
            :event-id="event.id"
            @update:open="
                (open: boolean) => {
                    if (!open) editing = null;
                }
            "
        />
        <ConfirmDialog
            v-model:open="confirmingDelete"
            :title="$t('Delete :name?', { name: deleting?.name ?? '' })"
            :description="$t('The team is removed from this event.')"
            :confirm-label="$t('Delete team')"
            @confirm="remove"
        />
    </div>
</template>
