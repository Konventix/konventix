<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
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
    create as createGallery,
    edit as editGallery,
    index as galleriesIndex,
} from '@/routes/admin/galleries';
import { index as moderationIndex } from '@/routes/admin/moderation';

/**
 * A brand's galleries (ADR-0077). Brand-bound: the brand filter defaults
 * from the console selection; the event filter is optional and never
 * defaults, because a gallery without an event belongs to the list too.
 *
 * "Open reports" links to the moderation queue only for a console user who
 * may open it (a link that answers 403 is worse than plain text).
 */
type GalleryRow = Konventix.Gallery.Data.GalleryRowData;

interface PaginatedGalleries {
    data: GalleryRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    galleries: PaginatedGalleries;
    brands: { id: string; name: string }[];
    events: { id: string; name: string }[];
    canModerate: boolean;
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
        state: string | null;
        visibility: string | null;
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
    () => galleriesIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

const {
    selectionDefs,
    chips,
    onFilterChange: onSelectionFilterChange,
    onReset,
} = useSelectionListFilters({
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
        name: 'event',
        label: trans('Events'),
        value: props.filters.event,
        options: props.events.map((event) => ({
            value: event.id,
            label: event.name,
        })),
    },
    {
        name: 'state',
        label: trans('Status'),
        value: props.filters.state,
        options: [
            { value: 'draft', label: trans('Draft') },
            { value: 'published', label: trans('Published') },
        ],
    },
    {
        name: 'visibility',
        label: trans('Visible to'),
        value: props.filters.visibility,
        options: [
            { value: 'public', label: trans('Everyone') },
            { value: 'members', label: trans('Members') },
            { value: 'event', label: trans('Event participants') },
        ],
    },
]);

const createUrl = computed(
    () =>
        createGallery({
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
    currentPage: props.galleries.current_page,
    lastPage: props.galleries.last_page,
    total: props.galleries.total,
    from: props.galleries.from,
    to: props.galleries.to,
}));

function visibilityLabel(row: GalleryRow): string {
    return {
        public: trans('Everyone'),
        members: trans('Members'),
        event: trans('Event participants'),
    }[row.visibility];
}

const columns = computed<ColumnDef<GalleryRow>[]>(() => [
    col.primary<GalleryRow>('name', {
        label: trans('Name'),
        href: (gallery) => editGallery(gallery.id),
        sortable: true,
    }),
    col.text<GalleryRow>('brandName', {
        label: trans('Brand'),
        muted: true,
    }),
    col.text<GalleryRow>('eventName', { label: trans('Event') }),
    col.badge<GalleryRow>('visibility', {
        label: trans('Visible to'),
        variant: () => 'outline',
        text: visibilityLabel,
    }),
    col.badge<GalleryRow>('state', {
        label: trans('Status'),
        variant: (gallery) =>
            gallery.state === 'published' ? 'default' : 'outline',
        text: (gallery) =>
            [
                gallery.state === 'published'
                    ? trans('Published')
                    : trans('Draft'),
                gallery.moving ? trans('Moving…') : null,
            ]
                .filter(Boolean)
                .join(' · '),
    }),
    col.number<GalleryRow>('imageCount', { label: trans('Images') }),
    col.link<GalleryRow>('openReports', {
        label: trans('Open reports'),
        href: (gallery) =>
            props.canModerate && gallery.openReports > 0
                ? moderationIndex({ query: { kind: 'reports' } })
                : null,
    }),
]);
</script>

<template>
    <Head :title="$t('Galleries')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Galleries')"
            :description="
                $t(
                    'Photo galleries of the brand, shown on its site once published.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search galleries…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onSelectionFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Button as-child>
                    <Link :href="createUrl">
                        <Plus class="size-4" />
                        {{ $t('New gallery') }}
                    </Link>
                </Button>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="galleries-table"
            :columns="columns"
            :data="props.galleries.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('galleries')"
            :empty="{
                message: $t('No galleries yet — create the first one.'),
                action: { label: $t('New gallery'), href: createUrl },
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
