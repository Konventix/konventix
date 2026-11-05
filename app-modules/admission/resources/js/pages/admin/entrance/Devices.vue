<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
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
import { NativeSelect } from '@/components/ui/native-select';
import { RowActions } from '@/components/ui/row-actions';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import {
    formatDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import {
    lane,
    lock,
    revoke,
    store,
} from '@/routes/admin/events/entrance/devices';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';
import {
    lanePayload,
    lanesOf,
    NO_LANE,
} from '../../../components/entrance/lanePlacement';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.EntranceDeviceRowData;
type Option = Konventix.Admission.Data.CheckpointOptionData;
type LaneOption = Konventix.Admission.Data.LaneOptionData;
type Issued = Konventix.Admission.Data.IssuedDevicePairingData;

/**
 * Einlass → Devices (entrance PWA design §4.2, D-ENT-01). The list of the
 * event's door devices, "Add device", the pairing QR shown once, and Revoke.
 * A device may stand on one lane of its checkpoint (#655, D-BDG-13), chosen
 * when it is added and changeable on the row; only that checkpoint's lanes
 * are offered.
 *
 * Each device can carry a PIN lock for its door app (#657, D-LCK-01): set,
 * changed or removed in a dialog, together with the idle time. The PIN is
 * checked on the tablet itself, offline, so the dialog says it is a barrier
 * against accidents and casual misuse and not strong security (D-LCK-02);
 * the server never sends the PIN or its hash back.
 *
 * The pairing token reaches this page once, in `issued`; closing the dialog
 * reloads that prop away, so the token is gone from the page too. No
 * unsaved-changes guard on the add form: it lives in a dialog and creates a
 * credential, it is not an edit form.
 */
const props = defineProps<{
    tabs: Tabs;
    devices: Row[];
    checkpoints: Option[];
    lanes: LaneOption[];
    defaultExpiresAt: string;
    issued: Issued | null;
}>();

const adding = ref(false);
const pairingOpen = ref(props.issued !== null);
const copied = ref(false);

const labelField = useFormField('label', { scope: 'device' });

const form = useForm<{
    label: string;
    checkpointId: string | null;
    laneId: string;
    expiresAt: string;
}>({
    label: '',
    checkpointId: props.checkpoints[0]?.id ?? null,
    laneId: NO_LANE,
    expiresAt: toLocalDateTimeInput(props.defaultExpiresAt),
});

const revokeForm = useForm({});

/** The idle times the door offers; 0 = it only locks with the button. */
const IDLE_CHOICES = [0, 1, 5, 15];

const lockRow = ref<Row | null>(null);
const lockForm = useForm<{
    pin: string;
    removePin: boolean;
    idleMinutes: number;
}>({ pin: '', removePin: false, idleMinutes: 5 });

function openLock(row: Row): void {
    lockForm.reset();
    lockForm.clearErrors();
    lockForm.idleMinutes = row.lockIdleMinutes;
    lockRow.value = row;
}

function submitLock(removePin = false): void {
    const row = lockRow.value;

    if (row === null) {
        return;
    }

    lockForm
        .transform((data) => ({
            ...data,
            removePin,
            pin: removePin ? '' : data.pin,
        }))
        .put(lock({ event: props.tabs.eventId, device: row.id }).url, {
            preserveScroll: true,
            onSuccess: () => {
                lockRow.value = null;
                lockForm.reset();
            },
        });
}

function idleLabel(minutes: number): string {
    return minutes === 0
        ? trans('Never')
        : trans(':count minute(s)', { count: String(minutes) });
}

function lockSummary(row: Row): string {
    if (row.status === 'revoked') {
        return '—';
    }

    return row.hasLockPin
        ? `${trans('PIN set')} · ${idleLabel(row.lockIdleMinutes)}`
        : trans('No PIN');
}

watch(
    () => props.issued,
    (issued) => {
        pairingOpen.value = issued !== null;
        copied.value = false;
    },
);

const hasDoors = computed(() => props.checkpoints.length > 0);

/** The lanes of the checkpoint chosen in the dialog. */
const formLanes = computed(() => lanesOf(props.lanes, form.checkpointId));

watch(
    () => form.checkpointId,
    () => {
        form.laneId = NO_LANE;
    },
);

function openAdd(): void {
    form.reset();
    form.clearErrors();
    form.checkpointId = props.checkpoints[0]?.id ?? null;
    form.laneId = NO_LANE;
    form.expiresAt = toLocalDateTimeInput(props.defaultExpiresAt);
    adding.value = true;
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        laneId: lanePayload(data.laneId),
        expiresAt: toInstant(data.expiresAt),
    })).post(store(props.tabs.eventId).url, {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
        },
        onError: () => void focusFirstInvalid(),
    });
}

/** Moves a scanner to a lane of its checkpoint, or back to the checkpoint. */
function setLane(row: Row, value: string): void {
    router.post(
        lane({ event: props.tabs.eventId, device: row.id }).url,
        { laneId: lanePayload(value) },
        { preserveScroll: true },
    );
}

function deviceActions(row: Row): RowAction[] {
    if (row.status === 'revoked') {
        return [];
    }

    return [
        {
            label: trans('PIN lock…'),
            onSelect: () => openLock(row),
        },
        {
            label: trans('Revoke'),
            destructive: true,
            confirm: {
                title: trans('Revoke :device', { device: row.label }),
                body: trans(
                    ':device stops working with its next request and wipes itself. Scans it has not synced yet are lost.',
                    { device: row.label },
                ),
                confirmLabel: trans('Revoke'),
            },
            onSelect: () =>
                revokeForm.post(
                    revoke({ event: props.tabs.eventId, device: row.id }).url,
                    { preserveScroll: true },
                ),
        },
    ];
}

/** Closing the dialog drops the token from the page as well as from the screen. */
function closePairing(): void {
    pairingOpen.value = false;
    router.reload({ only: ['issued'] });
}

async function copyLink(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = true;
    } catch {
        copied.value = false;
    }
}

function statusClass(status: Row['status']): string {
    return status === 'active'
        ? 'text-success'
        : status === 'revoked'
          ? 'text-danger'
          : 'text-text-muted';
}

function statusLabel(status: Row['status']): string {
    return status === 'active'
        ? trans('Active')
        : status === 'revoked'
          ? trans('Revoked')
          : trans('Expired');
}
</script>

<template>
    <Head :title="$t('Devices · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'The scanners and tablets that check people in at the door',
                    )
                }}
            </p>
            <Button size="sm" @click="openAdd">
                <Plus class="size-4" />
                {{ $t('Add device') }}
            </Button>
        </div>

        <p
            v-if="devices.length === 0"
            class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
            data-test="devices-empty"
        >
            {{ $t('No devices yet. Add one to let a tablet check people in.') }}
        </p>

        <Table v-else sticky-first data-test="devices-table">
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Label') }}</TableHead>
                    <TableHead>{{ $t('Checkpoint') }}</TableHead>
                    <TableHead>{{ $t('Lane') }}</TableHead>
                    <TableHead>{{ $t('PIN lock') }}</TableHead>
                    <TableHead>{{ $t('Status') }}</TableHead>
                    <TableHead>{{ $t('Last seen') }}</TableHead>
                    <TableHead>{{ $t('Valid until') }}</TableHead>
                    <TableHead>{{ $t('Created by') }}</TableHead>
                    <TableHead>{{ $t('Created') }}</TableHead>
                    <TableHead align="right">
                        <span class="sr-only">{{ $t('Actions') }}</span>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="row in devices" :key="row.id">
                    <TableCell class="font-medium">{{ row.label }}</TableCell>
                    <TableCell>{{ row.checkpointName ?? '—' }}</TableCell>
                    <TableCell data-test="device-lane-cell">
                        <NativeSelect
                            v-if="
                                row.status === 'active' &&
                                lanesOf(lanes, row.checkpointId).length > 0
                            "
                            :model-value="row.laneId ?? NO_LANE"
                            :aria-label="
                                $t('Lane: :device', { device: row.label })
                            "
                            data-test="device-lane"
                            @update:model-value="
                                (value: unknown) => setLane(row, String(value))
                            "
                        >
                            <option :value="NO_LANE">
                                {{ $t('Whole checkpoint') }}
                            </option>
                            <option
                                v-for="option in lanesOf(
                                    lanes,
                                    row.checkpointId,
                                )"
                                :key="option.id"
                                :value="option.id"
                            >
                                {{ option.name }}
                            </option>
                        </NativeSelect>
                        <span v-else>{{ row.laneName ?? '—' }}</span>
                    </TableCell>
                    <TableCell data-test="device-lock-cell">
                        {{ lockSummary(row) }}
                    </TableCell>
                    <TableCell :class="statusClass(row.status)">
                        {{ statusLabel(row.status) }}
                    </TableCell>
                    <TableCell>
                        {{
                            row.lastSeenAt === null
                                ? $t('Never')
                                : formatDateTime(row.lastSeenAt)
                        }}
                    </TableCell>
                    <TableCell>
                        {{
                            row.expiresAt === null
                                ? '—'
                                : formatDateTime(row.expiresAt)
                        }}
                    </TableCell>
                    <TableCell>{{ row.createdByName ?? '—' }}</TableCell>
                    <TableCell>{{ formatDateTime(row.createdAt) }}</TableCell>
                    <TableCell align="right">
                        <RowActions
                            :actions="deviceActions(row)"
                            :label="$t('More actions')"
                        />
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <!-- Add device -->
        <Dialog v-model:open="adding">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Add device') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'After saving you get a pairing code to scan with the tablet. It is shown only once.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <form
                    class="flex flex-col gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <div class="grid gap-2">
                        <Label :for="labelField.id">{{ $t('Label') }}</Label>
                        <Input
                            v-bind="labelField.inputAttrs(form.errors.label)"
                            v-model="form.label"
                            maxlength="60"
                            autocomplete="off"
                            required
                        />
                        <InputError
                            :id="labelField.errorId"
                            :message="form.errors.label"
                        />
                    </div>

                    <div v-if="hasDoors" class="grid gap-2">
                        <Label for="device-checkpoint">{{
                            $t('Checkpoint')
                        }}</Label>
                        <Select v-model="form.checkpointId">
                            <SelectTrigger id="device-checkpoint">
                                <SelectValue
                                    :placeholder="$t('Choose a checkpoint')"
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in checkpoints"
                                    :key="option.id"
                                    :value="option.id"
                                >
                                    {{ option.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.checkpointId" />
                    </div>
                    <div v-if="formLanes.length > 0" class="grid gap-2">
                        <Label for="device-lane">{{ $t('Lane') }}</Label>
                        <Select v-model="form.laneId">
                            <SelectTrigger id="device-lane">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="NO_LANE">
                                    {{ $t('Whole checkpoint') }}
                                </SelectItem>
                                <SelectItem
                                    v-for="option in formLanes"
                                    :key="option.id"
                                    :value="option.id"
                                >
                                    {{ option.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.laneId" />
                    </div>
                    <p v-else-if="!hasDoors" class="text-sm text-text-muted">
                        {{
                            $t(
                                'This event has no door checkpoint yet, so “Haupteingang” is created with the device.',
                            )
                        }}
                    </p>

                    <DateTimeField
                        id="device-expires-at"
                        v-model="form.expiresAt"
                        :label="$t('Valid until')"
                        :hint="
                            $t(
                                'After this moment the device is locked out and has to be paired again.',
                            )
                        "
                        :error="form.errors.expiresAt"
                        required
                    />

                    <div class="flex items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            :disabled="form.processing"
                            @click="adding = false"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Create device') }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <!-- PIN lock (#657) -->
        <Dialog
            :open="lockRow !== null"
            @update:open="(open: boolean) => !open && (lockRow = null)"
        >
            <DialogContent v-if="lockRow">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('PIN lock: :device', { device: lockRow.label }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'With a PIN the door app locks after the idle time and with its Lock button. Nothing works until the PIN is entered, so everyone working this door needs it.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <form
                    class="flex flex-col gap-4"
                    novalidate
                    @submit.prevent="submitLock(false)"
                >
                    <p
                        class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'The tablet checks the PIN itself, also offline. That keeps accidents and casual misuse away; it is not strong security.',
                            )
                        }}
                    </p>
                    <div class="grid gap-2">
                        <Label for="device-lock-pin">
                            {{
                                lockRow.hasLockPin
                                    ? $t(
                                          'New PIN (empty keeps the current one)',
                                      )
                                    : $t('PIN (4 to 8 digits)')
                            }}
                        </Label>
                        <Input
                            id="device-lock-pin"
                            v-model="lockForm.pin"
                            type="password"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            maxlength="8"
                            autocomplete="off"
                            data-test="device-lock-pin"
                        />
                        <InputError :message="lockForm.errors.pin" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="device-lock-idle">{{
                            $t('Lock after being idle for')
                        }}</Label>
                        <NativeSelect
                            id="device-lock-idle"
                            v-model="lockForm.idleMinutes"
                            data-test="device-lock-idle"
                        >
                            <option
                                v-for="minutes in IDLE_CHOICES"
                                :key="minutes"
                                :value="minutes"
                            >
                                {{ idleLabel(minutes) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="lockForm.errors.idleMinutes" />
                    </div>
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'Changes reach the door with its next sync; a door that is offline keeps the old PIN. If the PIN is forgotten, set a new one or remove it here: the door unlocks itself once it has synced.',
                            )
                        }}
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            :disabled="lockForm.processing"
                            @click="lockRow = null"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                        <Button
                            v-if="lockRow.hasLockPin"
                            type="button"
                            variant="secondary"
                            :disabled="lockForm.processing"
                            data-test="device-lock-remove"
                            @click="submitLock(true)"
                        >
                            {{ $t('Remove PIN') }}
                        </Button>
                        <Button
                            type="submit"
                            :disabled="lockForm.processing"
                            data-test="device-lock-save"
                        >
                            {{ $t('Save') }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <!-- The pairing QR, shown once -->
        <Dialog
            :open="pairingOpen"
            @update:open="(open: boolean) => !open && closePairing()"
        >
            <DialogContent v-if="issued">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Pair :device', { device: issued.label }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'Scan this code with the tablet’s camera app. It is shown only once: closing this window loses it for good.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <!-- Server-rendered SVG from bacon/bacon-qr-code, not user input. -->
                <div
                    v-if="issued.qrSvg"
                    class="mx-auto w-64 max-w-full rounded-lg bg-surface p-2 [&>svg]:size-full"
                    role="img"
                    :aria-label="
                        $t('Pairing code for :device', { device: issued.label })
                    "
                    data-test="pairing-qr"
                    v-html="issued.qrSvg"
                />
                <p
                    v-else
                    class="text-sm text-text-muted"
                    data-test="pairing-no-host"
                >
                    {{
                        $t(
                            'This brand has no domain yet, so there is no pairing link. Paste the device code into the door app instead.',
                        )
                    }}
                </p>

                <div class="grid gap-2">
                    <Label for="pairing-token">{{ $t('Device code') }}</Label>
                    <Input
                        id="pairing-token"
                        :model-value="issued.token"
                        readonly
                        class="font-mono text-xs"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        v-if="issued.pairUrl"
                        type="button"
                        variant="secondary"
                        @click="copyLink(issued.pairUrl)"
                    >
                        <component :is="copied ? Check : Copy" class="size-4" />
                        {{ copied ? $t('Copied') : $t('Copy link') }}
                    </Button>
                    <Button type="button" @click="closePairing">
                        {{ $t('Done') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </EntranceTabs>
</template>
