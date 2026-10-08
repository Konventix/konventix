<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    create as createCoupon,
    index as couponsIndex,
} from '@/routes/admin/coupons';
import { couponStatusLabel } from '../../../lib/labels';
import { couponColumns } from './columns';
import type { CouponRow } from './columns';

/**
 * The coupon index (coupons spec §9): what each coupon takes off, where and
 * for whom, how often it was used and how much it granted. Archived coupons
 * show only under their own status filter.
 */
interface PaginatedCoupons {
    data: CouponRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    coupons: PaginatedCoupons;
    brands: { id: string; name: string }[];
    events: { id: string; name: string }[];
    filters: DataTableFilters & {
        brand: string | null;
        status: string | null;
        event: string | null;
    };
}>();

const selection = useConsoleSelection();

const {
    filters,
    setSearch,
    setFilter,
    toggleSort,
    setPerPage,
    setPage,
    navigate,
} = useDataTable(
    () => couponsIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: null,
        labels: {
            brands: trans('Brands'),
            events: trans('Events'),
            allBrands: trans('All brands'),
            allEvents: trans('All events'),
        },
    });

const filterDefs = computed<DataTableFilterDef[]>(() => [
    ...selectionDefs.value,
    {
        name: 'status',
        label: trans('Status'),
        value: props.filters.status,
        options: [
            'active',
            'scheduled',
            'expired',
            'switched_off',
            'archived',
        ].map((value) => ({ value, label: couponStatusLabel(value) })),
    },
    {
        name: 'event',
        label: trans('Event'),
        value: props.filters.event,
        options: props.events.map((event) => ({
            value: event.id,
            label: event.name,
        })),
    },
]);

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.coupons.current_page,
    lastPage: props.coupons.last_page,
    total: props.coupons.total,
    from: props.coupons.from,
    to: props.coupons.to,
}));

const columns = couponColumns();
</script>

<template>
    <Head :title="$t('Coupons')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Coupons')"
            :description="$t('Discount codes for registrations and the shop')"
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search name…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Button v-if="selection?.brandId" as-child>
                    <Link :href="createCoupon().url">
                        <Plus class="size-4" />
                        {{ $t('New coupon') }}
                    </Link>
                </Button>
                <Button v-else disabled>
                    <Plus class="size-4" />
                    {{ $t('New coupon') }}
                </Button>
            </template>
        </DataTableToolbar>

        <p
            v-if="!selection?.brandId"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('Pick a brand in the console shell to add a coupon.') }}
        </p>

        <DataTable
            data-test="coupons-table"
            :columns="columns"
            :data="coupons.data"
            :sorting="sorting"
            :row-count="coupons.total"
            :pagination="pagination"
            :get-row-id="(row: CouponRow) => row.id"
            :items-label="$t('coupons')"
            :empty="{ message: $t('No coupons yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
