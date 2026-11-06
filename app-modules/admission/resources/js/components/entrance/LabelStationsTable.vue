<script setup lang="ts">
import { Checkbox } from '@/components/ui/checkbox';
import { NativeSelect } from '@/components/ui/native-select';
import { RowActions } from '@/components/ui/row-actions';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import {
    printerStateClass,
    printerStateLabel,
    showsPrinter,
    statusClass,
    statusLabel,
    warningText,
} from './labelStationStatus';
import { placementValue } from './lanePlacement';
import type { PlacementOption } from './lanePlacement';

type Row = Konventix.Admission.Data.LabelStationRowData;

/**
 * The stations table of Einlass → Label stations (D-BDG-02, D-BDG-13): one
 * row per station with its assignment, status, printer and jobs. Display
 * only: the page decides what a row's actions do and sends the changes.
 */
defineProps<{
    stations: Row[];
    options: PlacementOption[];
    actions: (row: Row) => RowAction[];
}>();

const emit = defineEmits<{
    setPlacement: [row: Row, value: string];
    setPrintOnCheckIn: [row: Row, enabled: boolean];
}>();
</script>

<template>
    <Table sticky-first data-test="stations-table">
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
                                emit('setPlacement', row, String(value))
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
                            emit('setPrintOnCheckIn', row, $event === true)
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
                                    time: formatDateTime(row.statusReportedAt),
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
                        :actions="actions(row)"
                        :label="$t('More actions')"
                    />
                </TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>
