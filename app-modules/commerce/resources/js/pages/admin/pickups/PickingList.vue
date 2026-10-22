<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import { Button } from '@/components/ui/button';
import { index as pickupsIndex } from '@/routes/admin/events/pickups';
import { csv as pickingListCsv } from '@/routes/admin/events/pickups/picking-list';

/**
 * Kommissionierliste (F5d): the goods the paid pickup orders of this event
 * ask for, added up per product variant — total, packed, still to pack and
 * already handed over, with the deposit charged for those units. For the
 * buying and the packing; the CSV is the same table in the console's Excel
 * dialect, and the download is recorded in the audit trail.
 */
const props = defineProps<{
    eventId: string;
    pickupPoint: Konventix.Commerce.Data.PickupPointStatusData;
    orderCount: number;
    rows: Konventix.Commerce.Data.PickingListRowData[];
}>();

type Row = Konventix.Commerce.Data.PickingListRowData;

const hasDeposit = computed(() =>
    props.rows.some((row) => row.depositGross !== null),
);

const columns = computed<ColumnDef<Row>[]>(() => [
    col.text<Row>('label', { label: trans('Product') }),
    col.text<Row>('sku', {
        label: trans('SKU'),
        muted: true,
        mono: true,
        priority: 'low',
    }),
    col.number<Row>('total', { label: trans('Total') }),
    col.number<Row>('prepared', { label: trans('Prepared') }),
    col.number<Row>('open', { label: trans('Still to prepare') }),
    col.number<Row>('handedOver', { label: trans('Handed over') }),
    ...(hasDeposit.value
        ? [
              col.money<Row>('depositGross', {
                  label: trans('Deposit (gross)'),
                  currency: (row) => row.currency,
              }),
          ]
        : []),
]);
</script>

<template>
    <Head :title="$t('Picking list')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Picking list')"
            :description="
                pickupPoint.state === 'one'
                    ? $t(':count paid orders to collect at :point', {
                          count: String(orderCount),
                          point: pickupPoint.names[0],
                      })
                    : $t(':count paid orders to collect', {
                          count: String(orderCount),
                      })
            "
        >
            <Button as-child variant="outline" class="min-h-11">
                <Link
                    :href="pickupsIndex(eventId).url"
                    data-test="back-to-pickups"
                    >{{ $t('Pickups') }}</Link
                >
            </Button>
            <Button v-if="rows.length > 0" as-child class="min-h-11">
                <a
                    :href="pickingListCsv(eventId).url"
                    download
                    data-test="picking-list-csv"
                >
                    <Download aria-hidden="true" />
                    {{ $t('Download CSV') }}
                </a>
            </Button>
        </AdminPageHeader>

        <DataTable
            :columns="columns"
            :data="rows"
            :get-row-id="(row: Row) => `${row.variantId}-${row.currency}`"
            :empty="{
                message: $t(
                    'Nobody has paid for goods to collect at this event yet.',
                ),
            }"
        />

        <p class="text-xs text-text-muted">
            {{
                $t(
                    'Total is what the paid orders ask for, less what refunds took back. Prepared counts every unit of a line that is packed or handed over; still to prepare is the rest. The deposit is what was charged for those units, after refunds.',
                )
            }}
        </p>
    </div>
</template>
