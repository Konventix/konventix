<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import {
    disqualify as disqualifyEntrant,
    withdraw as withdrawEntrant,
} from '@/routes/admin/entrants';
import TeamRosterEditor from './TeamRosterEditor.vue';

type EntrantRow = Konventix.Competition.Data.EntrantRosterRowData;

/**
 * The entered rosters of one competition: edit a roster, withdraw or
 * disqualify a team. Both are terminal, and a disqualification while the
 * competition runs forfeits the team's bracket position, so each asks first
 * (final review, part 3, I2).
 */
const props = defineProps<{
    entrants: EntrantRow[];
    competitionStatus: string;
    teams: { id: string; name: string }[];
    people: Konventix.Competition.Data.PersonOptionData[];
    canManage: boolean;
}>();

const editing = defineModel<string | null>('editing', { required: true });

function toggleEditing(teamId: string): void {
    editing.value = editing.value === teamId ? null : teamId;
}

const ask = useConfirm();

async function withdraw(entrant: EntrantRow): Promise<void> {
    if (
        !(await ask({
            title: trans('Withdraw :team?', { team: entrant.teamName }),
            body: trans(
                'The team leaves this competition and its slot is freed. It cannot be undone.',
            ),
            confirmLabel: trans('Withdraw entry'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(withdrawEntrant(entrant.id).url, {}, { preserveScroll: true });
}

async function disqualify(entrant: EntrantRow): Promise<void> {
    if (
        !(await ask({
            title: trans('Disqualify :team?', { team: entrant.teamName }),
            body:
                props.competitionStatus === 'running'
                    ? trans(
                          'The team is taken out of every match it has still to play, and the bracket goes on without it. It cannot be undone.',
                      )
                    : trans(
                          'The team is out of this competition for good. It cannot be undone.',
                      ),
            confirmLabel: trans('Disqualify'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(
        disqualifyEntrant(entrant.id).url,
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <section class="flex flex-col gap-3">
        <h2 class="text-lg font-medium text-text">{{ $t('Entered') }}</h2>

        <p v-if="props.entrants.length === 0" class="text-sm text-text-muted">
            {{ $t('No full roster has entered yet.') }}
        </p>

        <article
            v-for="entrant in props.entrants"
            :key="entrant.id"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-surface-raised p-4"
        >
            <div class="flex min-w-0 flex-col">
                <span class="font-medium text-text">{{
                    entrant.teamName
                }}</span>
                <span class="text-sm text-text-muted">
                    {{
                        entrant.members
                            .map((member) => member.displayName)
                            .join(', ')
                    }}
                </span>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="props.canManage"
                    variant="ghost"
                    size="sm"
                    :aria-expanded="editing === entrant.teamId"
                    @click="toggleEditing(entrant.teamId)"
                    >{{ $t('Edit roster') }}</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    @click="withdraw(entrant)"
                    >{{ $t('Withdraw') }}</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    @click="disqualify(entrant)"
                    >{{ $t('Disqualify') }}</Button
                >
            </div>

            <TeamRosterEditor
                v-if="props.canManage && editing === entrant.teamId"
                class="w-full"
                :team-id="entrant.teamId"
                :team-name="entrant.teamName"
                :members="entrant.members"
                :teams="props.teams"
                :people="props.people"
            />
        </article>
    </section>
</template>
