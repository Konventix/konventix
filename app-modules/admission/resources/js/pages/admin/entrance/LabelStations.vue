<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref, watch } from 'vue';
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
    printOnCheckIn,
    revoke,
    store,
    testLabel,
} from '@/routes/admin/events/entrance/label-stations';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

type Tabs = Konventix.Admission.Data.EntranceTabsData;
type Row = Konventix.Admission.Data.LabelStationRowData;
type Option = Konventix.Admission.Data.CheckpointOptionData;
type Issued = Konventix.Admission.Data.IssuedLabelStationData;

/**
 * Einlass → Label stations (#655, D-BDG-02). The Raspberry Pi label printers
 * that pull the visitors' labels: enrol one (the token is shown once), see
 * when it last called and how many jobs are open or failed, send it a test
 * label for bring-up, and revoke it.
 *
 * The token reaches this page once, in `issued`; closing the dialog reloads
 * that prop away. No unsaved-changes guard on the add form: it lives in a
 * dialog and creates a credential.
 */
const props = defineProps<{
    tabs: Tabs;
    stations: Row[];
    checkpoints: Option[];
    defaultExpiresAt: string;
    issued: Issued | null;
}>();

const EVENT_WIDE = '__event__';

const adding = ref(false);
const issuedOpen = ref(props.issued !== null);
const copied = ref<string | null>(null);

const labelField = useFormField('label', { scope: 'station' });

const form = useForm<{
    label: string;
    checkpointId: string;
    rotate: string;
    expiresAt: string;
}>({
    label: '',
    checkpointId: EVENT_WIDE,
    rotate: '90',
    expiresAt: toLocalDateTimeInput(props.defaultExpiresAt),
});

const actionForm = useForm({});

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
        checkpointId:
            data.checkpointId === EVENT_WIDE ? null : data.checkpointId,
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
    <Head :title="$t('Label stations · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'The label printers at the door. A visitor’s label prints at their first check-in.',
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
                    <TableHead>{{ $t('Checkpoint') }}</TableHead>
                    <TableHead>{{ $t('Status') }}</TableHead>
                    <TableHead>{{ $t('Print on check-in') }}</TableHead>
                    <TableHead>{{ $t('Last seen') }}</TableHead>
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
                    <TableCell>{{
                        row.checkpointName ?? $t('Whole event')
                    }}</TableCell>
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
                    'With “Print on check-in”, a visitor’s label prints as soon as they are first checked in. Without it, the station only prints test labels and reprints.',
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
                        <Label for="station-checkpoint">{{
                            $t('Checkpoint')
                        }}</Label>
                        <Select v-model="form.checkpointId">
                            <SelectTrigger id="station-checkpoint">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="EVENT_WIDE">
                                    {{ $t('Whole event') }}
                                </SelectItem>
                                <SelectItem
                                    v-for="option in checkpoints"
                                    :key="option.id"
                                    :value="option.id"
                                >
                                    {{ option.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'A station at a checkpoint prints that door’s labels; a whole-event station prints the rest.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.checkpointId" />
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
