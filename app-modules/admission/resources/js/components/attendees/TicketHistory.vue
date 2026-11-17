<script setup lang="ts">
import PersonName from '@/components/PersonName.vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { checkInSourceLabel } from '../../lib/labels';

type HistoryRow = Konventix.Admission.Data.CheckInHistoryRowData;

/**
 * A ticket's full check-in history (attendee-list design §4.4), oldest
 * first: every scan and console check-in, accepted or rejected, with the
 * reason as a sentence and who recorded it — the door device, or the admin
 * at the console.
 */
defineProps<{ history: HistoryRow[] }>();
</script>

<template>
    <p v-if="history.length === 0" class="text-sm text-text-muted">
        {{ $t('This ticket has never been scanned or checked in.') }}
    </p>
    <Table v-else data-test="ticket-history">
        <TableHeader>
            <TableRow>
                <TableHead>
                    {{ $t('Time') }}
                </TableHead>
                <TableHead>
                    {{ $t('Direction') }}
                </TableHead>
                <TableHead>
                    {{ $t('Result') }}
                </TableHead>
                <TableHead>
                    {{ $t('Checkpoint') }}
                </TableHead>
                <TableHead>
                    {{ $t('By') }}
                </TableHead>
            </TableRow>
        </TableHeader>
        <TableBody>
            <TableRow v-for="row in history" :key="row.id">
                <TableCell class="whitespace-nowrap">
                    {{ formatDateTime(row.scannedAt) }}
                </TableCell>
                <TableCell>
                    {{ row.direction === 'in' ? $t('In') : $t('Out') }}
                </TableCell>
                <TableCell>
                    <span v-if="row.result === 'accepted'" class="text-success">
                        {{ $t('Accepted') }}
                    </span>
                    <span v-else class="text-danger">
                        {{ $t('Rejected')
                        }}<template v-if="row.reason">
                            — {{ row.reason }}</template
                        >
                    </span>
                    <span
                        v-if="row.cancelledAt !== null"
                        class="ml-2 text-xs text-text-muted"
                        :title="
                            formatDateTime(row.cancelledAt) +
                            (row.cancelledByDeviceLabel
                                ? ' · ' + row.cancelledByDeviceLabel
                                : '')
                        "
                        data-test="history-cancelled"
                    >
                        {{ $t('Cancelled') }}
                    </span>
                </TableCell>
                <TableCell>
                    {{ row.checkpointName ?? '—' }}
                    <span class="text-xs text-text-muted">
                        ({{ checkInSourceLabel(row.source) }})
                    </span>
                </TableCell>
                <TableCell>
                    <template v-if="row.source === 'console'">
                        <PersonName
                            :name="row.actorName"
                            :username="row.actorUsername"
                            :fallback="$t('An admin')"
                        />
                    </template>
                    <template v-else>
                        {{ row.deviceLabel ?? $t('Door device') }}
                    </template>
                </TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>
