<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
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
import { RowActions } from '@/components/ui/row-actions';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import type { RowAction } from '@/lib/rowActions';
import {
    destroy,
    store,
    update,
} from '@/routes/admin/events/entrance/checkpoints/lanes';

type Row = Konventix.Admission.Data.CheckpointRowData;
type Lane = Konventix.Admission.Data.LaneData;

/**
 * The lanes ("Spuren") of one checkpoint, on the Checkpoints tab (#655,
 * D-BDG-13): add, rename, delete. A lane is where a scanner and a label
 * printer are paired; deleting one does not delete them, they fall back to
 * the checkpoint. One dialog serves add and rename; a delete is a
 * confirmation.
 */
const props = defineProps<{ eventId: string; checkpoint: Row }>();

const editing = ref<{ id: string | null } | null>(null);
const nameField = useFormField('name', { scope: 'lane' });
const form = useForm<{ name: string }>({ name: '' });
const deleteForm = useForm({});

function openAdd(): void {
    form.reset();
    form.clearErrors();
    editing.value = { id: null };
}

function openRename(lane: Lane): void {
    form.clearErrors();
    form.name = lane.name;
    editing.value = { id: lane.id };
}

function submit(): void {
    const target = editing.value;

    if (target === null) {
        return;
    }

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
        },
        onError: () => void focusFirstInvalid(),
    };

    if (target.id === null) {
        form.post(
            store({ event: props.eventId, checkpoint: props.checkpoint.id })
                .url,
            options,
        );
    } else {
        form.put(
            update({
                event: props.eventId,
                checkpoint: props.checkpoint.id,
                lane: target.id,
            }).url,
            options,
        );
    }
}

function laneActions(lane: Lane): RowAction[] {
    return [
        {
            label: trans('Rename'),
            icon: Pencil,
            inline: true,
            onSelect: () => openRename(lane),
        },
        {
            label: trans('Delete'),
            icon: Trash2,
            destructive: true as const,
            confirm: {
                title: trans('Delete :name', { name: lane.name }),
                body: trans(
                    'Its scanners and label printers are not deleted; they fall back to :checkpoint as a whole.',
                    { checkpoint: props.checkpoint.name },
                ),
                confirmLabel: trans('Delete'),
            },
            onSelect: () =>
                deleteForm.delete(
                    destroy({
                        event: props.eventId,
                        checkpoint: props.checkpoint.id,
                        lane: lane.id,
                    }).url,
                    { preserveScroll: true },
                ),
        },
    ];
}
</script>

<template>
    <div class="grid gap-1" data-test="lanes-cell">
        <p
            v-for="lane in checkpoint.lanes"
            :key="lane.id"
            class="flex items-center justify-between gap-2"
            data-test="lane-row"
        >
            <span>
                {{ lane.name }}
                <span class="text-sm text-text-muted">
                    ·
                    {{
                        $t(':devices scanners, :stations printers', {
                            devices: String(lane.deviceCount),
                            stations: String(lane.stationCount),
                        })
                    }}
                </span>
            </span>
            <RowActions
                :actions="laneActions(lane)"
                :label="$t('Lane actions')"
            />
        </p>
        <InputError
            :message="(deleteForm.errors as Record<string, string>).lane"
        />
        <Button
            type="button"
            size="sm"
            variant="secondary"
            class="w-fit"
            data-test="add-lane"
            @click="openAdd"
        >
            <Plus class="size-4" />
            {{ $t('Add lane') }}
        </Button>

        <Dialog
            :open="editing !== null"
            @update:open="(open: boolean) => !open && (editing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {{
                            editing?.id === null
                                ? $t('Add lane')
                                : $t('Rename lane')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t('A lane of :checkpoint.', {
                                checkpoint: checkpoint.name,
                            })
                        }}
                    </DialogDescription>
                </DialogHeader>
                <form
                    class="flex flex-col gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <div class="grid gap-2">
                        <Label :for="nameField.id">{{ $t('Name') }}</Label>
                        <Input
                            v-bind="nameField.inputAttrs(form.errors.name)"
                            v-model="form.name"
                            maxlength="60"
                            autocomplete="off"
                            required
                        />
                        <InputError
                            :id="nameField.errorId"
                            :message="form.errors.name"
                        />
                    </div>
                    <div class="flex items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            :disabled="form.processing"
                            @click="editing = null"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Save') }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
