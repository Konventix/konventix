<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { destroy, update } from '@/routes/admin/events/staffing/crew/teams';

type Row = Konventix.Staffing.Data.CrewRowData;
type Team = Konventix.Staffing.Data.RosterTeamData;

/**
 * One cell of the crew matrix (#661): a person in a team and what they do
 * there, as free text of at most 60 characters. "Leitung", "Vertreter" and
 * "Mitglied" are offered as one-tap suggestions and are nothing else; the text
 * gives no right and nothing reads it. An empty text with "Save" puts the
 * person in the team without a function; "Take out of the team" empties the
 * cell (refused while the person still holds a shift of that team).
 */
const props = defineProps<{
    open: boolean;
    eventId: string;
    row: Row | null;
    team: Team | null;
    canManage: boolean;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const page = usePage();
const root = ref<HTMLFormElement | null>(null);
const functionText = ref('');
const submitting = ref(false);
const field = computed(() =>
    useFormField('function', {
        scope: `crew-cell-${props.row?.id}-${props.team?.id}`,
        hint: true,
    }),
);
const teamField = useFormField('teamId', { scope: 'crew-cell' });

const cell = computed(
    () =>
        props.row?.cells.find(
            (candidate) => candidate.teamId === props.team?.id,
        ) ?? null,
);
const errors = computed(
    () => page.props.errors as Record<string, string | undefined>,
);

watch(
    () => props.open,
    (open) => {
        if (open) {
            functionText.value = cell.value?.function ?? '';
        }
    },
    { immediate: true },
);

function save(): void {
    if (!props.row || !props.team || submitting.value) {
        return;
    }

    submitting.value = true;
    router.put(
        update({
            event: props.eventId,
            member: props.row.id,
            team: props.team.id,
        }).url,
        {
            function:
                functionText.value.trim() === ''
                    ? null
                    : functionText.value.trim(),
        },
        {
            preserveScroll: true,
            onSuccess: () => emit('update:open', false),
            onError: () => void focusFirstInvalid(root.value),
            onFinish: () => (submitting.value = false),
        },
    );
}

function clear(): void {
    if (!props.row || !props.team || submitting.value) {
        return;
    }

    submitting.value = true;
    router.delete(
        destroy({
            event: props.eventId,
            member: props.row.id,
            team: props.team.id,
        }).url,
        {
            preserveScroll: true,
            onSuccess: () => emit('update:open', false),
            onFinish: () => (submitting.value = false),
        },
    );
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent v-if="row && team">
            <DialogHeader>
                <DialogTitle>
                    {{
                        $t(':person in :team', {
                            person: row.displayName,
                            team: team.name,
                        })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        cell?.fromShift
                            ? $t(
                                  'Through a shift of this team. Saving makes it your own entry.',
                              )
                            : $t(
                                  'What this person does in the team. Free text, no rights come with it.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form
                ref="root"
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="save"
            >
                <div class="grid gap-2">
                    <Label :for="field.id">{{ $t('Function') }}</Label>
                    <Input
                        v-model="functionText"
                        v-bind="field.inputAttrs(errors.function)"
                        maxlength="60"
                        :disabled="!canManage"
                        autocomplete="off"
                    />
                    <div :id="field.hintId" class="flex flex-wrap gap-2">
                        <Button
                            v-for="suggestion in [
                                $t('Lead'),
                                $t('Deputy'),
                                $t('Member'),
                            ]"
                            :key="suggestion"
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="!canManage"
                            @click="functionText = suggestion"
                        >
                            {{ suggestion }}
                        </Button>
                    </div>
                    <InputError
                        :id="field.errorId"
                        :message="errors.function"
                    />
                </div>
                <div aria-live="polite">
                    <InputError
                        :id="teamField.errorId"
                        :message="errors.teamId"
                    />
                </div>
                <div v-if="canManage" class="flex flex-wrap items-center gap-3">
                    <Button type="submit" :disabled="submitting">
                        {{ $t('Save') }}
                    </Button>
                    <Button
                        v-if="cell"
                        type="button"
                        variant="outline"
                        :disabled="submitting"
                        @click="clear"
                    >
                        {{ $t('Take out of the team') }}
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        @click="emit('update:open', false)"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
