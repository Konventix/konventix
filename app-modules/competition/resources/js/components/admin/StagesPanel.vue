<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    destroy as destroyStage,
    update as updateStage,
} from '@/routes/admin/competition-stages';
import { store as storeStage } from '@/routes/admin/competitions/stages';
import { formatLabel } from '../public/labels';
import StageFormFields from './StageFormFields.vue';

/**
 * The competition's stages in running order (board design §9.3): a group
 * stage into playoffs is two rows. "Add stage" appends one; a later stage
 * that has not started can be edited or, while undrawn, removed. How many
 * advance is asked here but stored on the stage before (ruling 2 of the board
 * plan), so the editor of a stage is prefilled with the number on the row
 * above it.
 *
 * `canManage` comes from the controller's own `Gate::allows(ManageCompetitions)`
 * — the same capability the store/update/destroy routes authorize — never
 * hard-coded, so a viewer without it sees the list but neither the buttons
 * nor the forms.
 *
 * The add form starts collapsed (#679): open under the list it read as the
 * first stage's own settings, which live in the competition's "First stage"
 * card and are saved with the page. A successful add collapses it again; a
 * validation error leaves it open with its errors. The editor (#681) opens
 * inside the row of the stage it changes, one stage at a time, and shares the
 * fields (`StageFormFields`) with the add form but nothing else: its own
 * state, its own Save and Cancel. The first stage has no editor here (its
 * hint points at "First stage"), nor has a stage that has started
 * (`started`: drawn or holding results; the server refuses it too).
 *
 * The advance count of the **last** stage is not shown: it is written when a
 * stage is added behind it and read only by the stage after it, so on the
 * last stage it is either nothing or a leftover and would read as a setting
 * of this stage.
 */
const props = defineProps<{
    competitionId: string;
    stages: Konventix.Competition.Data.StageRowData[];
    formats: string[];
    canManage: boolean;
}>();

const form = useForm({
    name: '',
    format: 'single_elimination',
    entrySource: 'previous_stage',
    advanceCount: 4 as number | null,
    settings: null as Konventix.Competition.Data.StageData['settings'],
});

const editForm = useForm({
    name: '',
    format: 'single_elimination',
    entrySource: 'previous_stage',
    advanceCount: null as number | null,
    settings: null as Konventix.Competition.Data.StageData['settings'],
});

/** A refusal of the Action itself (a stage that has started, a draw that won the race), not of one field. */
const deskError = computed(
    () => (editForm.errors as Record<string, string | undefined>).desk,
);

const adding = ref(false);
const editing = ref<string | null>(null);

function add(): void {
    form.post(storeStage(props.competitionId).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            adding.value = false;
        },
    });
}

function cancel(): void {
    form.reset();
    form.clearErrors();
    adding.value = false;
}

function remove(stage: Konventix.Competition.Data.StageRowData): void {
    router.delete(destroyStage(stage.id).url, { preserveScroll: true });
}

/** A later stage the editor is offered on: not the first, not started. */
function editable(stage: Konventix.Competition.Data.StageRowData): boolean {
    return props.canManage && stage.sequence > 1 && !stage.started;
}

function edit(
    stage: Konventix.Competition.Data.StageRowData,
    index: number,
): void {
    editForm.clearErrors();
    editForm.name = stage.name;
    editForm.format = stage.format;
    editForm.entrySource = stage.entrySource;
    // Stored on the stage before: the number the row above hands on.
    editForm.advanceCount = props.stages[index - 1]?.advanceCount ?? null;
    editForm.settings = stage.settings
        ? JSON.parse(JSON.stringify(stage.settings))
        : null;
    editing.value = stage.id;
}

function save(stage: Konventix.Competition.Data.StageRowData): void {
    editForm.put(updateStage(stage.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
        },
    });
}

function cancelEdit(): void {
    editForm.clearErrors();
    editing.value = null;
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Stages') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <ol class="flex flex-col gap-2">
                <li
                    v-for="(stage, index) in props.stages"
                    :key="stage.id"
                    class="flex flex-col gap-3 rounded-md border border-border px-3 py-2 text-sm"
                    :data-stage-row="stage.id"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <span>
                            {{ stage.sequence }}. {{ stage.name }} ·
                            {{ formatLabel(stage.format) }}
                            <template
                                v-if="
                                    stage.advanceCount !== null &&
                                    index < props.stages.length - 1
                                "
                            >
                                ·
                                {{
                                    $t(':count advance', {
                                        count: String(stage.advanceCount),
                                    })
                                }}
                            </template>
                            <span
                                v-if="stage.sequence === 1"
                                class="block text-xs text-muted-foreground"
                            >
                                {{ $t('Its settings are above, under') }}
                                <a href="#first-stage" class="underline">{{
                                    $t('First stage')
                                }}</a
                                >.
                            </span>
                        </span>
                        <span
                            v-if="editing !== stage.id"
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                v-if="editable(stage)"
                                type="button"
                                size="sm"
                                variant="outline"
                                data-action="edit-stage"
                                @click="edit(stage, index)"
                            >
                                {{ $t('Edit stage') }}
                            </Button>
                            <Button
                                v-if="
                                    props.canManage &&
                                    stage.sequence > 1 &&
                                    !stage.generated
                                "
                                size="sm"
                                variant="outline"
                                @click="remove(stage)"
                            >
                                {{ $t('Remove stage') }}
                            </Button>
                        </span>
                    </div>

                    <form
                        v-if="props.canManage && editing === stage.id"
                        class="flex flex-col gap-3 border-t border-border pt-3"
                        novalidate
                        data-form="edit-stage"
                        @submit.prevent="save(stage)"
                    >
                        <div>
                            <h3 class="text-sm font-medium">
                                {{
                                    $t('Edit stage :number', {
                                        number: String(stage.sequence),
                                    })
                                }}
                            </h3>
                            <p class="text-sm text-muted-foreground">
                                {{
                                    $t(
                                        'Saves this stage only. How many advance is kept on stage :number.',
                                        { number: String(stage.sequence - 1) },
                                    )
                                }}
                            </p>
                        </div>
                        <p
                            v-if="deskError"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ deskError }}
                        </p>
                        <StageFormFields
                            v-model:name="editForm.name"
                            v-model:format="editForm.format"
                            v-model:entry-source="editForm.entrySource"
                            v-model:advance-count="editForm.advanceCount"
                            v-model:settings="editForm.settings"
                            :id-prefix="`edit-stage-${stage.id}`"
                            :formats="props.formats"
                            :errors="editForm.errors"
                        />
                        <div class="flex gap-2">
                            <Button
                                type="submit"
                                :disabled="editForm.processing"
                                >{{ $t('Save') }}</Button
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                @click="cancelEdit"
                                >{{ $t('Cancel') }}</Button
                            >
                        </div>
                    </form>
                </li>
            </ol>

            <Button
                v-if="props.canManage && !adding"
                type="button"
                variant="outline"
                class="self-start"
                @click="adding = true"
            >
                {{ $t('Add another stage') }}
            </Button>

            <form
                v-if="props.canManage && adding"
                class="flex flex-col gap-3"
                novalidate
                @submit.prevent="add"
            >
                <div>
                    <h3 class="text-sm font-medium">
                        {{ $t('Add another stage') }}
                    </h3>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Adds a stage after the last one. The stages above stay as they are.',
                            )
                        }}
                    </p>
                </div>
                <StageFormFields
                    v-model:name="form.name"
                    v-model:format="form.format"
                    v-model:entry-source="form.entrySource"
                    v-model:advance-count="form.advanceCount"
                    v-model:settings="form.settings"
                    id-prefix="new-stage"
                    :formats="props.formats"
                    :errors="form.errors"
                />
                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{
                        $t('Add stage')
                    }}</Button>
                    <Button type="button" variant="ghost" @click="cancel">{{
                        $t('Cancel')
                    }}</Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
