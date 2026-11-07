<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { useConfirm } from '@/composables/useConfirm';
import { inviteCode } from '@/routes/admin/competition-teams';
import {
    decline as declineEntrant,
    fill as fillEntrant,
} from '@/routes/admin/entrants';
import TeamRosterEditor from './TeamRosterEditor.vue';

type EntrantRow = Konventix.Competition.Data.EntrantRosterRowData;

/**
 * §5.4's prompt: every incomplete roster with the two choices the design
 * names, fill it up from the interested list or decline it and free the slot.
 * Which roster editor is open is the page's (`editing`), because a team that
 * fills up moves to the entered list and its editor stays open.
 */
const props = defineProps<{
    entrants: EntrantRow[];
    interested: Konventix.Competition.Data.EntrantInterestedData[];
    teams: { id: string; name: string }[];
    people: Konventix.Competition.Data.PersonOptionData[];
    canManage: boolean;
}>();

const editing = defineModel<string | null>('editing', { required: true });

function toggleEditing(teamId: string): void {
    editing.value = editing.value === teamId ? null : teamId;
}

const picked = ref<Record<string, string[]>>({});

function selection(entrantId: string): string[] {
    return picked.value[entrantId] ?? [];
}

function toggle(entrantId: string, userId: string, on: boolean): void {
    const current = new Set(selection(entrantId));

    if (on) {
        current.add(userId);
    } else {
        current.delete(userId);
    }

    picked.value = { ...picked.value, [entrantId]: [...current] };
}

function fill(entrant: EntrantRow): void {
    router.post(
        fillEntrant(entrant.id).url,
        { userIds: selection(entrant.id) },
        {
            preserveScroll: true,
            onSuccess: () =>
                (picked.value = { ...picked.value, [entrant.id]: [] }),
        },
    );
}

/**
 * Decline is a terminal entrant state, so it asks first (final review,
 * part 3, I2).
 */
const ask = useConfirm();

async function decline(entrant: EntrantRow): Promise<void> {
    if (
        !(await ask({
            title: trans('Decline :team?', { team: entrant.teamName }),
            body: trans(
                'The entry is withdrawn as an incomplete roster, its members are notified, and the slot is freed. It cannot be undone.',
            ),
            confirmLabel: trans('Decline entry'),
            cancelLabel: trans('Keep it'),
            destructive: true,
        }))
    ) {
        return;
    }

    router.post(declineEntrant(entrant.id).url, {}, { preserveScroll: true });
}

function regenerate(entrant: EntrantRow): void {
    router.post(inviteCode(entrant.teamId).url, {}, { preserveScroll: true });
}
</script>

<template>
    <section class="flex flex-col gap-4">
        <h2 class="text-lg font-medium text-text">
            {{ $t('Incomplete rosters') }}
        </h2>
        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Each of these holds a slot. Fill it from the interested list, or decline it and free the slot. The competition cannot start while any of them is left.',
                )
            }}
        </p>

        <article
            v-for="entrant in props.entrants"
            :key="entrant.id"
            class="flex flex-col gap-3 rounded-xl border border-border bg-surface-raised p-4"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="font-medium text-text">
                    {{ entrant.teamName }}
                </h3>
                <span class="text-sm text-warning">{{
                    $tChoice(
                        '{1} :count player short|[0,*] :count players short',
                        entrant.missing,
                    )
                }}</span>
            </div>

            <ul class="flex flex-wrap gap-2 text-sm text-text-muted">
                <li v-for="member in entrant.members" :key="member.userId">
                    {{ member.displayName }}
                </li>
            </ul>

            <fieldset
                v-if="props.interested.length > 0"
                class="flex flex-col gap-2"
            >
                <legend class="text-sm text-text-muted">
                    {{ $t('Interested') }}
                </legend>

                <label
                    v-for="person in props.interested"
                    :key="person.userId"
                    class="flex items-start gap-2 text-sm text-text"
                >
                    <Checkbox
                        :model-value="
                            selection(entrant.id).includes(person.userId)
                        "
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                toggle(
                                    entrant.id,
                                    person.userId,
                                    value === true,
                                )
                        "
                    />
                    <span>
                        {{ person.displayName }}
                        <span v-if="person.note" class="text-text-muted"
                            >— {{ person.note }}</span
                        >
                    </span>
                </label>
            </fieldset>

            <p v-else class="text-sm text-text-muted">
                {{ $t('Nobody registered interest in this competition.') }}
            </p>

            <div class="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    :disabled="selection(entrant.id).length === 0"
                    @click="fill(entrant)"
                >
                    {{ $t('Fill up') }}
                </Button>
                <Button variant="outline" size="sm" @click="decline(entrant)">{{
                    $t('Decline')
                }}</Button>
                <Button
                    variant="ghost"
                    size="sm"
                    @click="regenerate(entrant)"
                    >{{ $t('New invite code') }}</Button
                >
                <Button
                    v-if="props.canManage"
                    variant="ghost"
                    size="sm"
                    :aria-expanded="editing === entrant.teamId"
                    @click="toggleEditing(entrant.teamId)"
                    >{{ $t('Edit roster') }}</Button
                >
            </div>

            <TeamRosterEditor
                v-if="props.canManage && editing === entrant.teamId"
                :team-id="entrant.teamId"
                :team-name="entrant.teamName"
                :members="entrant.members"
                :teams="props.teams"
                :people="props.people"
            />
        </article>
    </section>
</template>
