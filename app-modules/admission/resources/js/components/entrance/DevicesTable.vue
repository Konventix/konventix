<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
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
import { idleLabel } from './deviceLock';
import { lanesOf, NO_LANE } from './lanePlacement';

type Row = Konventix.Admission.Data.EntranceDeviceRowData;

/**
 * The devices table of Einlass → Devices (D-ENT-01): one row per door device
 * with its lane, PIN lock summary and status. Display only: the page decides
 * what a row's actions do and sends the lane change.
 */
defineProps<{
    devices: Row[];
    lanes: Konventix.Admission.Data.LaneOptionData[];
    actions: (row: Row) => RowAction[];
}>();

const emit = defineEmits<{ setLane: [row: Row, value: string] }>();

function lockSummary(row: Row): string {
    if (row.status === 'revoked') {
        return '—';
    }

    return row.hasLockPin
        ? `${trans('PIN set')} · ${idleLabel(row.lockIdleMinutes)}`
        : trans('No PIN');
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
    <Table sticky-first data-test="devices-table">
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
                        :aria-label="$t('Lane: :device', { device: row.label })"
                        data-test="device-lane"
                        @update:model-value="
                            (value: unknown) =>
                                emit('setLane', row, String(value))
                        "
                    >
                        <option :value="NO_LANE">
                            {{ $t('Whole checkpoint') }}
                        </option>
                        <option
                            v-for="option in lanesOf(lanes, row.checkpointId)"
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
                        :actions="actions(row)"
                        :label="$t('More actions')"
                    />
                </TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>
