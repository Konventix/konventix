<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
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
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import {
    destroy,
    store,
    update,
} from '@/routes/admin/events/entrance/checkpoints';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.CheckpointRowData;

/**
 * Einlass → Checkpoints (entrance PWA design §4.3): the event's doors. Add,
 * rename, delete while unused. The console checkpoint is never listed. One
 * dialog serves add and rename; a delete is a confirmation. No unsaved-changes
 * guard: both live in dialogs and are single-field.
 */
const props = defineProps<{ tabs: Tabs; checkpoints: Row[] }>();

const editing = ref<{ id: string | null } | null>(null);
const deleting = ref<Row | null>(null);

const nameField = useFormField('name', { scope: 'checkpoint' });
const form = useForm({ name: '' });
const deleteForm = useForm({});

function openAdd(): void {
    form.reset();
    form.clearErrors();
    editing.value = { id: null };
}

function openRename(row: Row): void {
    form.clearErrors();
    form.name = row.name;
    editing.value = { id: row.id };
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
        form.post(store(props.tabs.eventId).url, options);
    } else {
        form.put(
            update({ event: props.tabs.eventId, checkpoint: target.id }).url,
            options,
        );
    }
}

function confirmDelete(): void {
    if (deleting.value === null) {
        return;
    }

    deleteForm.delete(
        destroy({ event: props.tabs.eventId, checkpoint: deleting.value.id })
            .url,
        {
            preserveScroll: true,
            onSuccess: () => {
                deleting.value = null;
            },
        },
    );
}
</script>

<template>
    <Head :title="$t('Checkpoints · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-text-muted">
                {{ $t('The doors where devices check people in') }}
            </p>
            <Button size="sm" @click="openAdd">
                <Plus class="size-4" />
                {{ $t('Add checkpoint') }}
            </Button>
        </div>

        <p
            v-if="checkpoints.length === 0"
            class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
            data-test="checkpoints-empty"
        >
            {{
                $t(
                    'No door checkpoints yet. “Haupteingang” is created with the first device.',
                )
            }}
        </p>

        <div v-else class="overflow-x-auto rounded-lg border border-border">
            <table
                class="w-full text-left text-sm"
                data-test="checkpoints-table"
            >
                <thead class="bg-subtle text-text-muted">
                    <tr>
                        <th scope="col" class="px-3 py-2">{{ $t('Name') }}</th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Devices') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            {{ $t('Check-ins') }}
                        </th>
                        <th scope="col" class="px-3 py-2">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in checkpoints"
                        :key="row.id"
                        class="border-t border-border"
                    >
                        <th scope="row" class="px-3 py-2 font-medium">
                            {{ row.name }}
                        </th>
                        <td class="px-3 py-2">{{ row.deviceCount }}</td>
                        <td class="px-3 py-2">{{ row.checkInCount }}</td>
                        <td class="px-3 py-2">
                            <div class="flex justify-end gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    @click="openRename(row)"
                                >
                                    <Pencil class="size-4" />
                                    {{ $t('Rename') }}
                                    <span class="sr-only">{{ row.name }}</span>
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    :disabled="!row.deletable"
                                    @click="deleting = row"
                                >
                                    <Trash2 class="size-4" />
                                    {{ $t('Delete') }}
                                    <span class="sr-only">{{ row.name }}</span>
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Add / rename -->
        <Dialog
            :open="editing !== null"
            @update:open="(open: boolean) => !open && (editing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {{
                            editing?.id === null
                                ? $t('Add checkpoint')
                                : $t('Rename checkpoint')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ $t('Door staff pick a checkpoint by this name.') }}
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

        <!-- Delete -->
        <Dialog
            :open="deleting !== null"
            @update:open="(open: boolean) => !open && (deleting = null)"
        >
            <DialogContent v-if="deleting">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Delete :name', { name: deleting.name }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                ':name is removed for good. This only works while no device and no check-in belongs to it.',
                                { name: deleting.name },
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <InputError
                    :message="
                        (deleteForm.errors as Record<string, string>).checkpoint
                    "
                />
                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="deleteForm.processing"
                        @click="deleting = null"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="deleteForm.processing"
                        @click="confirmDelete"
                    >
                        {{ $t('Delete') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </EntranceTabs>
</template>
