<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import { log as entranceLog } from '@/routes/admin/events/entrance';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';
import { logColumns } from '../../../components/entrance/logColumns';
import type { LogRow } from '../../../components/entrance/logColumns';
import LogFilters from '../../../components/entrance/LogFilters.vue';

/**
 * The check-in log of one event's entrance (entrance PWA design §4.5): every
 * row newest first, in the event's time, with the filters of the spec. The
 * filters and the paging are query parameters on the same route; the server
 * (`CheckInLogController`) reads them.
 */
interface PaginatedRows {
    data: LogRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

type LogFilterValues = {
    result: string | null;
    checkpoint: string | null;
    from: string | null;
    to: string | null;
};

const props = defineProps<{
    tabs: Konventix.Admission.Data.EntranceTabsData;
    rows: PaginatedRows;
    filters: DataTableFilters & LogFilterValues;
    checkpoints: Konventix.Admission.Data.CheckInLogCheckpointData[];
    timezone: string;
}>();

const { filters, setFilter, setPage } = useDataTable(
    () => entranceLog(props.tabs.eventId).url,
    { ...props.filters },
);

const columns = computed(() => logColumns(props.timezone));

const pagination = computed(() => ({
    currentPage: props.rows.current_page,
    lastPage: props.rows.last_page,
    total: props.rows.total,
    from: props.rows.from,
    to: props.rows.to,
}));

const emptyMessage = computed(() =>
    props.filters.result ||
    props.filters.checkpoint ||
    props.filters.from ||
    props.filters.to
        ? trans('No check-ins match these filters.')
        : trans('Nothing has been scanned at this event yet.'),
);
</script>

<template>
    <Head :title="$t('Check-in log · :event', { event: tabs.eventName })" />

    <EntranceTabs :tabs="tabs">
        <div class="flex flex-col gap-4">
            <AdminPageHeader
                :title="$t('Check-in log')"
                :description="
                    $t(
                        'Every scan and console check-in of this event, newest first. Times are in :zone.',
                        { zone: timezone },
                    )
                "
            />

            <LogFilters
                :filters="filters as LogFilterValues"
                :checkpoints="checkpoints"
                :timezone="timezone"
                @update:filter="setFilter"
            />

            <DataTable
                data-test="check-in-log-table"
                :columns="columns"
                :data="rows.data"
                :get-row-id="(row: LogRow) => row.id"
                :pagination="pagination"
                :items-label="$t('check-ins')"
                :empty="{ message: emptyMessage }"
                @update:page="setPage"
            />
        </div>
    </EntranceTabs>
</template>
