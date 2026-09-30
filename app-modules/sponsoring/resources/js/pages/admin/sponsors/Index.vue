<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTable from '@/components/admin/DataTable.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    create as createSponsor,
    edit as editSponsor,
    index as sponsorsIndex,
} from '@/routes/admin/sponsors';

/**
 * A brand's sponsors (event sponsors design §4 "Sponsors"). Each event
 * picks its own from this list; "Events" says how many already did, which
 * is also why "Delete" may be refused on the edit page (D-SPO-05).
 *
 * The link column opens the sponsor's site in a new tab like every sponsor
 * link (D-SPO-09). Brand and status are toolbar filters declared once on
 * the backend and once here (.ai/rules/pages.md).
 */
type SponsorRow = Konventix.Sponsoring.Data.SponsorRowData;

interface PaginatedSponsors {
    data: SponsorRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    sponsors: PaginatedSponsors;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & { brand: string | null; status: string | null };
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => sponsorsIndex().url, props.filters);

const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
    },
    {
        name: 'status',
        label: trans('Status'),
        value: props.filters.status,
        options: [
            { value: 'active', label: trans('Active') },
            { value: 'inactive', label: trans('Inactive') },
        ],
    },
]);

const createUrl = computed(
    () =>
        createSponsor({
            query: props.filters.brand ? { brand: props.filters.brand } : {},
        }).url,
);

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.sponsors.current_page,
    lastPage: props.sponsors.last_page,
    total: props.sponsors.total,
    from: props.sponsors.from,
    to: props.sponsors.to,
}));

const columns: ColumnDef<SponsorRow>[] = [
    {
        id: 'logo',
        header: trans('Logo'),
        cell: ({ row }) =>
            row.original.logoUrl
                ? h('img', {
                      src: row.original.logoUrl,
                      alt: '',
                      class: 'h-8 w-auto max-w-24 object-contain',
                  })
                : h('span', { class: 'text-text-muted' }, '—'),
    },
    {
        accessorKey: 'name',
        header: trans('Name'),
        enableSorting: true,
        cell: ({ row }) =>
            h(
                Link,
                {
                    href: editSponsor(row.original.id).url,
                    class: 'font-medium hover:text-accent',
                },
                () => row.original.name,
            ),
    },
    {
        id: 'brand',
        header: trans('Brand'),
        cell: ({ row }) =>
            h('span', { class: 'text-text-muted' }, row.original.brandName),
    },
    {
        id: 'url',
        header: trans('Link'),
        cell: ({ row }) =>
            h(
                'a',
                {
                    href: row.original.url,
                    target: '_blank',
                    rel: 'noopener noreferrer',
                    class: 'break-all text-text-muted underline-offset-4 hover:underline',
                },
                [
                    row.original.url,
                    h(
                        'span',
                        { class: 'sr-only' },
                        trans('(opens in a new tab)'),
                    ),
                ],
            ),
    },
    {
        id: 'status',
        header: trans('Status'),
        cell: ({ row }) =>
            h(
                'span',
                {
                    class: row.original.active
                        ? 'rounded-full bg-success/15 px-2 py-0.5 text-xs text-success'
                        : 'rounded-full bg-subtle px-2 py-0.5 text-xs text-text-muted',
                },
                row.original.active ? trans('Active') : trans('Inactive'),
            ),
    },
    {
        id: 'events',
        header: trans('Events'),
        cell: ({ row }) => String(row.original.eventCount),
    },
];
</script>

<template>
    <Head :title="$t('Sponsors')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Sponsors')"
            :description="
                $t(
                    'The brand’s sponsors. Each event picks its own from this list.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search sponsors…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <Button as-child>
                    <Link :href="createUrl">
                        <Plus class="size-4" />
                        {{ $t('New sponsor') }}
                    </Link>
                </Button>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="sponsors-table"
            :columns="columns"
            :data="props.sponsors.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('sponsors')"
            :empty-message="$t('No sponsors yet — add the first one.')"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
