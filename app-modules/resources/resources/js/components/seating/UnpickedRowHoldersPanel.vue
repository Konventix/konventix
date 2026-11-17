<script setup lang="ts">
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import { DataTable, col } from '@/components/admin/data-table';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { personLabel } from '@/lib/personLabel';

/**
 * The organiser's list of row tickets without a seat (#614, D-RES-13): one
 * line per ticket of a row ticket that nobody has picked a seat for — the row,
 * the group, who holds the ticket (or "not handed out", then the buyer is the
 * one asked), the buyer, and when a reminder last went to the person who was
 * asked. Filterable by row, because a clan that books one row is read row by
 * row. The server proved the rows (`UnpickedRowHoldersQuery`,
 * `view-resources`); nothing here changes anything: no seat is assigned
 * automatically and check-in is not blocked, the mails ask and the organiser
 * can pick for a holder from the claims on the first tab.
 */
type Holder = Konventix.Resources.Data.UnpickedRowHolderData;

const props = defineProps<{ holders: Holder[] }>();

const filterId = useId();
const rowId = ref('');

/** The rows that have a ticket without a seat, by label. */
const rows = computed(() => {
    const seen = new Map<string, string>();

    for (const holder of props.holders) {
        seen.set(holder.rowId, holder.rowLabel);
    }

    return [...seen.entries()]
        .map(([id, label]) => ({ id, label }))
        .sort((a, b) =>
            a.label.localeCompare(b.label, undefined, { numeric: true }),
        );
});

const visible = computed(() =>
    rowId.value === ''
        ? props.holders
        : props.holders.filter((holder) => holder.rowId === rowId.value),
);

const columns: ColumnDef<Holder>[] = [
    col.primary<Holder>('rowLabel', {
        label: trans('Row'),
        href: (holder) => holder.registrationUrl,
    }),
    col.text<Holder>('groupName', { label: trans('Group'), muted: true }),
    col.text<Holder>('holderName', {
        label: trans('Holder'),
        text: (holder) =>
            personLabel(
                holder.holderName ?? trans('Not handed out'),
                holder.holderUsername,
            ),
    }),
    col.text<Holder>('buyerName', {
        label: trans('Buyer'),
        muted: true,
        text: (holder) =>
            personLabel(holder.buyerName, holder.buyerUsername) || '—',
    }),
    col.date<Holder>('lastReminderAt', {
        label: trans('Last reminder'),
        style: 'datetime',
    }),
];
</script>

<template>
    <div class="flex flex-col gap-3" data-test="unpicked-row-holders">
        <p class="max-w-prose text-sm text-text-muted">
            {{
                $t(
                    'Tickets of row tickets that nobody has picked a seat for yet. Holders, and buyers with tickets they have not handed on, are reminded seven days and one day before the event. No seat is assigned automatically and check-in is not blocked.',
                )
            }}
        </p>

        <div v-if="rows.length > 1" class="flex flex-col gap-1">
            <Label :for="filterId">{{ $t('Filter by row') }}</Label>
            <NativeSelect
                :id="filterId"
                v-model="rowId"
                class="max-w-xs"
                data-test="unpicked-row-filter"
            >
                <option value="">{{ $t('All rows') }}</option>
                <option v-for="row in rows" :key="row.id" :value="row.id">
                    {{ row.label }}
                </option>
            </NativeSelect>
        </div>

        <DataTable
            data-test="unpicked-row-holders-table"
            :columns="columns"
            :data="visible"
            :get-row-id="(holder: Holder) => holder.admissionId"
            :empty="{ message: $t('Every ticket of a row ticket has a seat.') }"
        />
    </div>
</template>
