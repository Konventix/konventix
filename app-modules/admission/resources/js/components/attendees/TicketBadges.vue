<script setup lang="ts">
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';

type Issuance = Konventix.Admission.Data.BadgeIssuanceRowData;

/**
 * A ticket's badge ledger (#759, D-BDG-25): every label and A6 that went out,
 * the way it went, and whether it repeats an earlier one of the same medium.
 */
defineProps<{ issuances: Issuance[] }>();
</script>

<template>
    <p v-if="issuances.length === 0" class="text-sm text-text-muted">
        {{ $t('No badge or label has been issued for this ticket yet.') }}
    </p>
    <Table v-else data-test="ticket-badges">
        <TableHeader>
            <TableRow>
                <TableHead>{{ $t('Time') }}</TableHead>
                <TableHead>{{ $t('Issued') }}</TableHead>
                <TableHead>{{ $t('Way') }}</TableHead>
                <TableHead>{{ $t('Reprint') }}</TableHead>
            </TableRow>
        </TableHeader>
        <TableBody>
            <TableRow v-for="row in issuances" :key="row.id">
                <TableCell class="whitespace-nowrap">
                    {{ formatDateTime(row.issuedAt) }}
                </TableCell>
                <TableCell>
                    {{
                        row.medium === 'a6' ? $t('A6 badge') : $t('Badge label')
                    }}
                </TableCell>
                <TableCell>
                    <template v-if="row.route === 'entrance'">
                        {{ $t('At the entrance') }}
                    </template>
                    <template v-else-if="row.route === 'console'">
                        {{ $t('From the console') }}
                    </template>
                    <template v-else-if="row.route === 'batch'">
                        {{ $t('Batch print') }}
                    </template>
                    <template v-else-if="row.route === 'download'">
                        {{ $t('Downloaded') }}
                    </template>
                </TableCell>
                <TableCell>{{ row.reprint ? $t('Yes') : '' }}</TableCell>
            </TableRow>
        </TableBody>
    </Table>
</template>
