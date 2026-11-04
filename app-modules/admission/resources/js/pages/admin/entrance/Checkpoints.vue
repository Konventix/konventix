<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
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
import { NativeSelect } from '@/components/ui/native-select';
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
import { plan } from '@/routes/admin/events/seating';
import CheckpointLanes from '../../../components/entrance/CheckpointLanes.vue';
import {
    stationChoices,
    stationGone,
} from '../../../components/entrance/checkpointStations';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.CheckpointRowData;
type Station = Konventix.Admission.Data.StationData;

/**
 * Einlass → Checkpoints (entrance PWA design §4.3): the event's doors. Add,
 * rename, delete while unused. The console checkpoint is never listed. One
 * dialog serves add and rename; a delete is a confirmation. No unsaved-changes
 * guard: both live in short dialogs. A door can be a pickup point (ADR-0087
 * point 6): its devices then hand over pre-ordered goods, online only.
 *
 * A door may also name the station of the event's plan it stands at (D-ADM-09):
 * a select of the stations on the plan now, a column with the station and a
 * link to the plan view turned to it, and "no longer on the plan" once the
 * station has left (the binding stays). The station never switches the pickup
 * point on by itself (ADR-0087 point 10): where the two disagree the row says
 * so, and the first case has a one-click fix.
 */
const props = defineProps<{
    tabs: Tabs;
    checkpoints: Row[];
    stations: Station[];
}>();

const editing = ref<{ id: string | null } | null>(null);

const nameField = useFormField('name', { scope: 'checkpoint' });
const pickupField = useFormField('handsOverPickups', {
    scope: 'checkpoint',
    hint: true,
});
const stationField = useFormField('stationId', {
    scope: 'checkpoint',
    hint: true,
});
const form = useForm<{
    name: string;
    handsOverPickups: boolean;
    stationId: string | null;
}>({ name: '', handsOverPickups: false, stationId: null });
const deleteForm = useForm({});
const hintForm = useForm({});

/** What the select offers for the door being edited (the plan's stations, plus its own if gone). */
const stationOptions = computed<Station[]>(() =>
    stationChoices(
        props.stations,
        props.checkpoints.find((row) => row.id === editing.value?.id)?.station,
    ),
);

const stationsMissing = computed(() => props.stations.length === 0);

function optionLabel(station: Station): string {
    return station.onPlan
        ? `${station.name} · ${station.typeLabel}`
        : trans(':name · :type (no longer on the plan)', {
              name: station.name,
              type: station.typeLabel,
          });
}

/** The plan view, turned to the station (D-RES-03). */
function planUrl(station: Station): string {
    return plan(
        { event: props.tabs.eventId },
        { query: { station: station.id } },
    ).url;
}

/** One click on the hint: the same door, its devices now hand over (I-CK1). */
function handOverPickups(row: Row): void {
    hintForm
        .transform(() => ({
            name: row.name,
            handsOverPickups: true,
            stationId: row.stationId,
        }))
        .put(update({ event: props.tabs.eventId, checkpoint: row.id }).url, {
            preserveScroll: true,
        });
}

function openAdd(): void {
    form.reset();
    form.clearErrors();
    editing.value = { id: null };
}

function openRename(row: Row): void {
    form.clearErrors();
    form.name = row.name;
    form.handsOverPickups = row.handsOverPickups;
    form.stationId = row.stationId;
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
                    <TableHead>{{ $t('Station') }}</TableHead>
                    <TableHead>{{ $t('Lanes') }}</TableHead>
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
                        <p
                            v-if="row.pickupHint === 'station_without_switch'"
                            class="mt-1 flex flex-wrap items-center gap-2 text-sm font-normal text-text-muted"
                            data-test="hint-station-without-switch"
                        >
                            {{
                                $t(
                                    'This checkpoint is at a pickup station, but its devices cannot hand over pickups.',
                                )
                            }}
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                :disabled="hintForm.processing"
                                data-test="hint-hand-over"
                                @click="handOverPickups(row)"
                            >
                                {{ $t('Hand over pickups here') }}
                            </Button>
                        </p>
                        <p
                            v-else-if="
                                row.pickupHint === 'switch_without_station'
                            "
                            class="mt-1 text-sm font-normal text-text-muted"
                            data-test="hint-switch-without-station"
                        >
                            {{
                                $t(
                                    'Its devices hand over pickups, but this checkpoint is not at a pickup station of the plan.',
                                )
                            }}
                        </p>
                    </TableCell>
                    <TableCell data-test="station-cell">
                        <span
                            v-if="row.stationId === null"
                            class="text-text-muted"
                        >
                            {{ $t('No station') }}
                        </span>
                        <span
                            v-else-if="stationGone(row)"
                            class="text-text-muted"
                            data-test="station-gone"
                        >
                            <template v-if="row.station">
                                {{ row.station.name }} ·
                            </template>
                            {{ $t('No longer on the plan') }}
                        </span>
                        <span v-else-if="row.station" class="grid">
                            <span>
                                {{ row.station.name }}
                                <span class="text-text-muted">
                                    · {{ row.station.typeLabel }}
                                </span>
                            </span>
                            <Link
                                :href="planUrl(row.station)"
                                class="w-fit text-sm underline underline-offset-4 hover:text-accent"
                                data-test="station-link"
                            >
                                {{ $t('Show on plan') }}
                            </Link>
                        </span>
                    </TableCell>
                    <TableCell>
                        <CheckpointLanes
                            :event-id="tabs.eventId"
                            :checkpoint="row"
                        />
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
        <InputError
            :message="(hintForm.errors as Record<string, string>).stationId"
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
                    <div class="grid gap-2">
                        <Label :for="stationField.id">{{
                            $t('Station')
                        }}</Label>
                        <NativeSelect
                            v-bind="
                                stationField.inputAttrs(form.errors.stationId)
                            "
                            v-model="form.stationId"
                            data-test="station-select"
                        >
                            <option :value="null">
                                {{ $t('No station') }}
                            </option>
                            <option
                                v-for="station in stationOptions"
                                :key="station.id"
                                :value="station.id"
                            >
                                {{ optionLabel(station) }}
                            </option>
                        </NativeSelect>
                        <p
                            :id="stationField.hintId"
                            class="text-sm text-text-muted"
                        >
                            {{
                                stationsMissing
                                    ? $t(
                                          'The published plan of this event has no station yet. Draw one in the plan editor.',
                                      )
                                    : $t(
                                          'Where on the plan this checkpoint stands. It is shown here and on the devices, and does not change what they may do.',
                                      )
                            }}
                        </p>
                        <InputError
                            :id="stationField.errorId"
                            :message="form.errors.stationId"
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
