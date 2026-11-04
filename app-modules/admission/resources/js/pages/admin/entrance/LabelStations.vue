<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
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
    place,
    printOnCheckIn,
    revoke,
    store,
    testLabel,
} from '@/routes/admin/events/entrance/label-stations';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';
import {
    printerStateClass,
    printerStateLabel,
    showsPrinter,
    statusClass,
    statusLabel,
    warningText,
} from '../../../components/entrance/labelStationStatus';
import {
    placementOptions,
    placementPayload,
    placementValue,
    WHOLE_EVENT,
} from '../../../components/entrance/lanePlacement';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.LabelStationRowData;
type Option = Konventix.Admission.Data.CheckpointOptionData;
type LaneOption = Konventix.Admission.Data.LaneOptionData;
type Issued = Konventix.Admission.Data.IssuedLabelStationData;

/**
 * Einlass → Label stations (#655, D-BDG-02). The Raspberry Pi label printers
 * that pull the visitors' labels: enrol one (the token is shown once), see
 * when it last called and how many jobs are open or failed, send it a test
 * label for bring-up, and revoke it.
 *
 * Where a station prints is one assignment (D-BDG-13): the whole event, all
 * lanes of a door, or one lane of a door. It is chosen when enrolling and can
 * be changed on the row.
 *
 * The token reaches this page once, in `issued`; closing the dialog reloads
 * that prop away. No unsaved-changes guard on the add form: it lives in a
 * dialog and creates a credential.
 */
const props = defineProps<{
    tabs: Tabs;
    stations: Row[];
    checkpoints: Option[];
    lanes: LaneOption[];
    defaultExpiresAt: string;
    issued: Issued | null;
}>();

const adding = ref(false);
const issuedOpen = ref(props.issued !== null);
const copied = ref<string | null>(null);

const labelField = useFormField('label', { scope: 'station' });

const form = useForm<{
    label: string;
    placement: string;
    rotate: string;
    expiresAt: string;
}>({
    label: '',
    placement: WHOLE_EVENT,
    rotate: '90',
    expiresAt: toLocalDateTimeInput(props.defaultExpiresAt),
});

const actionForm = useForm({});

/** The server names the field it refused: the checkpoint or the lane. */
const placementError = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return errors.checkpointId ?? errors.laneId;
});

const options = computed(() =>
    placementOptions(props.checkpoints, props.lanes),
);

watch(
    () => props.issued,
    (issued) => {
        issuedOpen.value = issued !== null;
        copied.value = null;
    },
);

function openAdd(): void {
    form.reset();
    form.clearErrors();
    form.expiresAt = toLocalDateTimeInput(props.defaultExpiresAt);
    adding.value = true;
}

function submit(): void {
    form.transform((data) => ({
        label: data.label,
        ...placementPayload(data.placement),
        rotate: Number(data.rotate),
        expiresAt: toInstant(data.expiresAt),
    })).post(store(props.tabs.eventId).url, {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
        },
        onError: () => void focusFirstInvalid(),
    });
}

function stationActions(row: Row): RowAction[] {
    if (row.status !== 'active') {
        return [];
    }

    return [
        {
            label: trans('Print test label'),
            onSelect: () =>
                actionForm.post(
                    testLabel({ event: props.tabs.eventId, station: row.id })
                        .url,
                    { preserveScroll: true },
                ),
        },
        {
            label: trans('Revoke'),
            destructive: true,
            confirm: {
                title: trans('Revoke :device', { device: row.label }),
                body: trans(
                    ':device stops printing with its next request. Labels it has not fetched yet are not printed.',
                    { device: row.label },
                ),
                confirmLabel: trans('Revoke'),
            },
            onSelect: () =>
                actionForm.post(
                    revoke({ event: props.tabs.eventId, station: row.id }).url,
                    { preserveScroll: true },
                ),
        },
    ];
}

/** Moves an enrolled station to another assignment. */
function setPlacement(row: Row, value: string): void {
    router.post(
        place({ event: props.tabs.eventId, station: row.id }).url,
        placementPayload(value),
        { preserveScroll: true },
    );
}

function setPrintOnCheckIn(row: Row, enabled: boolean): void {
    router.post(
        printOnCheckIn({ event: props.tabs.eventId, station: row.id }).url,
        { enabled },
        { preserveScroll: true },
    );
}

/** Closing the dialog drops the token from the page as well as from the screen. */
function closeIssued(): void {
    issuedOpen.value = false;
    router.reload({ only: ['issued'] });
}

async function copy(key: string, text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
    } catch {
        copied.value = null;
    }
}
</script>

<template>
    <Head :title="$t('Label stations · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'The label printers at the door. A visitor’s label prints at their first check-in, at the printer on the lane they were scanned in.',
                    )
                }}
            </p>
            <Button size="sm" @click="openAdd">
                <Plus class="size-4" />
                {{ $t('Add station') }}
            </Button>
        </div>

        <p
            v-if="stations.length === 0"
            class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
            data-test="stations-empty"
        >
            {{
                $t(
                    'No label stations yet. Add one to print labels at the door.',
                )
            }}
        </p>

        <Table v-else sticky-first data-test="stations-table">
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Label') }}</TableHead>
                    <TableHead>{{ $t('Assigned to') }}</TableHead>
                    <TableHead>{{ $t('Status') }}</TableHead>
                    <TableHead>{{ $t('Print on check-in') }}</TableHead>
                    <TableHead>{{ $t('Last seen') }}</TableHead>
                    <TableHead>{{ $t('Printer') }}</TableHead>
                    <TableHead>{{ $t('Open jobs') }}</TableHead>
                    <TableHead>{{ $t('Failed jobs') }}</TableHead>
                    <TableHead>{{ $t('Valid until') }}</TableHead>
                    <TableHead>{{ $t('Created by') }}</TableHead>
                    <TableHead align="right">
                        <span class="sr-only">{{ $t('Actions') }}</span>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="row in stations" :key="row.id">
                    <TableCell class="font-medium">{{ row.label }}</TableCell>
                    <TableCell data-test="station-placement-cell">
                        <NativeSelect
                            v-if="row.status === 'active'"
                            :model-value="placementValue(row)"
                            :aria-label="
                                $t('Assigned to: :station', {
                                    station: row.label,
                                })
                            "
                            data-test="station-placement"
                            @update:model-value="
                                (value: unknown) =>
                                    setPlacement(row, String(value))
                            "
                        >
                            <option
                                v-for="option in options"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                        <span v-else>
                            {{
                                row.checkpointName === null
                                    ? $t('Whole event')
                                    : row.laneName === null
                                      ? $t(':checkpoint (all lanes)', {
                                            checkpoint: row.checkpointName,
                                        })
                                      : $t(':checkpoint → :lane', {
                                            checkpoint: row.checkpointName,
                                            lane: row.laneName,
                                        })
                            }}
                        </span>
                    </TableCell>
                    <TableCell :class="statusClass(row.status)">
                        {{ statusLabel(row.status) }}
                    </TableCell>
                    <TableCell>
                        <Checkbox
                            v-if="row.status === 'active'"
                            :model-value="row.printOnCheckIn"
                            :aria-label="
                                $t('Print on check-in: :station', {
                                    station: row.label,
                                })
                            "
                            data-test="print-on-check-in"
                            @update:model-value="
                                setPrintOnCheckIn(row, $event === true)
                            "
                        />
                        <span v-else>—</span>
                    </TableCell>
                    <TableCell>
                        {{
                            row.lastSeenAt === null
                                ? $t('Never')
                                : formatDateTime(row.lastSeenAt)
                        }}
                    </TableCell>
                    <TableCell data-test="station-printer">
                        <template v-if="showsPrinter(row)">
                            <span
                                :class="printerStateClass(row.printerState)"
                                data-test="station-printer-state"
                            >
                                {{ printerStateLabel(row.printerState) }}
                            </span>
                            <span
                                v-if="row.statusReportedAt !== null"
                                class="block text-xs text-text-muted"
                                data-test="station-report"
                            >
                                {{
                                    $t('Client :version · reported :time', {
                                        version: row.clientVersion ?? '?',
                                        time: formatDateTime(
                                            row.statusReportedAt,
                                        ),
                                    })
                                }}
                            </span>
                            <span
                                v-if="row.statusDetail"
                                class="block text-xs text-text-muted"
                            >
                                {{ row.statusDetail }}
                            </span>
                            <span
                                v-if="warningText(row) !== null"
                                role="alert"
                                class="mt-1 block max-w-64 text-xs font-medium text-danger"
                                data-test="station-warning"
                            >
                                {{ warningText(row) }}
                            </span>
                        </template>
                        <span v-else>—</span>
                    </TableCell>
                    <TableCell>{{ row.openJobs }}</TableCell>
                    <TableCell>
                        <span :class="row.failedJobs > 0 ? 'text-danger' : ''">
                            {{ row.failedJobs }}
                        </span>
                        <span
                            v-if="row.lastFailure"
                            class="block text-xs text-text-muted"
                        >
                            {{ row.lastFailure }}
                        </span>
                    </TableCell>
                    <TableCell>
                        {{
                            row.expiresAt === null
                                ? '—'
                                : formatDateTime(row.expiresAt)
                        }}
                    </TableCell>
                    <TableCell>{{ row.createdByName ?? '—' }}</TableCell>
                    <TableCell align="right">
                        <RowActions
                            :actions="stationActions(row)"
                            :label="$t('More actions')"
                        />
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <p
            v-if="stations.length > 0"
            class="text-sm text-text-muted"
            data-test="print-on-check-in-hint"
        >
            {{
                $t(
                    'A label goes to the printer on the scanner’s lane. Without one, it goes to a printer for all lanes of that checkpoint, then to any printer at that checkpoint, and only if the checkpoint has none to a whole-event printer. If the lane’s printer is offline, a printer for all lanes takes over, otherwise the label waits for it. With “Print on check-in” off, a station only prints test labels and reprints, and a checkpoint whose printers are all off prints nothing.',
                )
            }}
        </p>

        <!-- Add station -->
        <Dialog v-model:open="adding">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Add station') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'After saving you get an access token for the Raspberry Pi. It is shown only once.',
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

                    <div class="grid gap-2">
                        <Label for="station-placement">{{
                            $t('Assigned to')
                        }}</Label>
                        <Select v-model="form.placement">
                            <SelectTrigger id="station-placement">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in options"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'A printer on a lane prints the labels of that lane’s scanners; one for all lanes serves the whole checkpoint.',
                                )
                            }}
                        </p>
                        <InputError :message="placementError" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="station-rotate">{{
                            $t('Label rotation')
                        }}</Label>
                        <Select v-model="form.rotate">
                            <SelectTrigger id="station-rotate">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="90">
                                    {{ $t('90° (Dymo LabelWriter 550)') }}
                                </SelectItem>
                                <SelectItem value="0">
                                    {{ $t('0° (reading orientation)') }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.rotate" />
                    </div>

                    <DateTimeField
                        id="station-expires-at"
                        v-model="form.expiresAt"
                        :label="$t('Valid until')"
                        :hint="
                            $t(
                                'After this moment the station is locked out and has to be enrolled again.',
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
                            {{ $t('Create station') }}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <!-- The token, shown once -->
        <Dialog
            :open="issuedOpen"
            @update:open="(open: boolean) => !open && closeIssued()"
        >
            <DialogContent v-if="issued">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('Token for :device', { device: issued.label }) }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'Put this token and the address below into the station’s configuration. It is shown only once: closing this window loses it for good.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <div v-if="issued.apiBase" class="grid gap-2">
                    <Label for="station-api-base">{{ $t('Address') }}</Label>
                    <Input
                        id="station-api-base"
                        :model-value="issued.apiBase"
                        readonly
                        class="font-mono text-xs"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="station-token">{{ $t('Token') }}</Label>
                    <Input
                        id="station-token"
                        :model-value="issued.token"
                        readonly
                        class="font-mono text-xs"
                        data-test="station-token"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="copy('token', issued.token)"
                    >
                        <component
                            :is="copied === 'token' ? Check : Copy"
                            class="size-4"
                        />
                        {{
                            copied === 'token' ? $t('Copied') : $t('Copy token')
                        }}
                    </Button>
                    <Button type="button" @click="closeIssued">
                        {{ $t('Done') }}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    </EntranceTabs>
</template>
