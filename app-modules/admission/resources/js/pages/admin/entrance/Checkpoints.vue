<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableNumber,
    TableRow,
} from '@/components/ui/table';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import type { RowAction } from '@/lib/rowActions';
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
 * guard: both live in short dialogs. A door can be a pickup point (ADR-0087
 * point 6): its devices then hand over pre-ordered goods, online only.
 */
const props = defineProps<{ tabs: Tabs; checkpoints: Row[] }>();

const editing = ref<{ id: string | null } | null>(null);

const nameField = useFormField('name', { scope: 'checkpoint' });
const pickupField = useFormField('handsOverPickups', {
    scope: 'checkpoint',
    hint: true,
});
const form = useForm({ name: '', handsOverPickups: false });
const deleteForm = useForm({});

function openAdd(): void {
    form.reset();
    form.clearErrors();
    editing.value = { id: null };
}

function openRename(row: Row): void {
    form.clearErrors();
    form.name = row.name;
    form.handsOverPickups = row.handsOverPickups;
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

function checkpointActions(row: Row): RowAction[] {
    return [
        {
            label: trans('Rename'),
            icon: Pencil,
            inline: true,
            onSelect: () => openRename(row),
        },
        // A checkpoint in use cannot be deleted (the server refuses it too).
        ...(row.deletable
            ? [
                  {
                      label: trans('Delete'),
                      icon: Trash2,
                      destructive: true as const,
                      confirm: {
                          title: trans('Delete :name', { name: row.name }),
                          body: trans(
                              ':name is removed for good. This only works while no device and no check-in belongs to it.',
                              { name: row.name },
                          ),
                          confirmLabel: trans('Delete'),
                      },
                      onSelect: () =>
                          deleteForm.delete(
                              destroy({
                                  event: props.tabs.eventId,
                                  checkpoint: row.id,
                              }).url,
                              { preserveScroll: true },
                          ),
                  },
              ]
            : []),
    ];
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

        <Table v-else sticky-first data-test="checkpoints-table">
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Name') }}</TableHead>
                    <TableHead align="right">{{ $t('Devices') }}</TableHead>
                    <TableHead align="right">{{ $t('Check-ins') }}</TableHead>
                    <TableHead align="right">
                        <span class="sr-only">{{ $t('Actions') }}</span>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="row in checkpoints" :key="row.id">
                    <TableCell class="font-medium">
                        <span class="flex flex-wrap items-center gap-2">
                            {{ row.name }}
                            <Badge
                                v-if="row.handsOverPickups"
                                variant="outline"
                                data-test="pickup-point-badge"
                            >
                                {{ $t('Pickup point') }}
                            </Badge>
                        </span>
                    </TableCell>
                    <TableCell align="right">
                        <TableNumber :value="row.deviceCount" />
                    </TableCell>
                    <TableCell align="right">
                        <TableNumber :value="row.checkInCount" />
                    </TableCell>
                    <TableCell align="right">
                        <RowActions
                            :actions="checkpointActions(row)"
                            :label="$t('More actions')"
                        />
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <InputError
            :message="(deleteForm.errors as Record<string, string>).checkpoint"
        />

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
                    <div class="flex items-start gap-3">
                        <Checkbox
                            class="mt-0.5"
                            :model-value="form.handsOverPickups"
                            v-bind="
                                pickupField.inputAttrs(
                                    form.errors.handsOverPickups,
                                )
                            "
                            data-test="pickup-point"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    (form.handsOverPickups = value === true)
                            "
                        />
                        <div class="grid gap-1">
                            <Label :for="pickupField.id">{{
                                $t('Pickup point')
                            }}</Label>
                            <p
                                :id="pickupField.hintId"
                                class="text-sm text-text-muted"
                            >
                                {{
                                    $t(
                                        'Devices at this checkpoint may look up pre-orders by their pickup code and hand them over, online only.',
                                    )
                                }}
                            </p>
                            <InputError
                                :id="pickupField.errorId"
                                :message="form.errors.handsOverPickups"
                            />
                        </div>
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
    </EntranceTabs>
</template>
