<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    edit as editVenue,
    index as venuesIndex,
    store as storeVenue,
} from '@/routes/admin/venues';
import type { VenueForm } from '../../../lib/venueForm';

/**
 * A row is exactly what `VenueData` carries plus its id (ADR-0009) — the
 * controller spreads the one into the other.
 */
type VenueRow = { id: string } & Konventix.Event.Data.VenueData;

interface PaginatedVenues {
    data: VenueRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    venues: PaginatedVenues;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & { brand: string | null };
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
    () => venuesIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection.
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

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.venues.current_page,
    lastPage: props.venues.last_page,
    total: props.venues.total,
    from: props.venues.from,
    to: props.venues.to,
}));

const open = ref(false);

/**
 * The create dialog asks for a name and an address and nothing else; the
 * rest of a venue — pictures, coordinates, arrival, parking — is the edit
 * page's, which is where a created venue lands. The shape is still the
 * whole `VenueData` (ADR-0009, `lib/venueForm`), so the endpoint receives
 * every key it validates, plus the brand the row is created in.
 */
const form = useForm<VenueForm & { brand_id: string }>({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    slug: null,
    description: null,
    addressLine1: '',
    addressLine2: null,
    postalCode: '',
    city: '',
    countryCode: 'DE',
    latitude: null,
    longitude: null,
    entryLatitude: null,
    entryLongitude: null,
    accessNotes: null,
    publicTransport: null,
    seatPlanReference: null,
    parkingSpots: [],
    loadingZones: [],
    imageMediaIds: [],
    primaryMediaId: null,
    openingTimes: [],
});

function openCreate(): void {
    form.reset();
    open.value = true;
}

function submit(): void {
    form.post(storeVenue().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}

const columns = computed(() => [
    col.primary<VenueRow>('name', {
        label: trans('Name'),
        href: (row) => editVenue(row.id),
        sortable: true,
    }),
    col.text<VenueRow>('addressLine1', {
        label: trans('Address'),
        muted: true,
        text: (row) => `${row.addressLine1}, ${row.postalCode} ${row.city}`,
    }),
    col.text<VenueRow>('city', {
        label: trans('City'),
        muted: true,
        sortable: true,
    }),
]);
</script>

<template>
    <Head :title="$t('Venues')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Venues')"
            :description="$t('Locations events take place at')"
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :search-placeholder="$t('Search venues…')"
            @update:search="setSearch"
            :filters="selectionDefs"
            :chips="chips"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Button @click="openCreate">
                    <Plus class="size-4" />
                    {{ $t('New venue') }}
                </Button>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="venues-table"
            :columns="columns"
            :data="props.venues.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('venues')"
            :empty="{ message: $t('No venues yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <Dialog v-model:open="open">
            <DialogContent class="max-h-[85vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{{ $t('Create venue') }}</DialogTitle>
                </DialogHeader>
                <form class="flex flex-col gap-4" @submit.prevent="submit">
                    <div class="grid gap-2">
                        <Label for="venue-brand">{{ $t('Brand') }}</Label>
                        <select
                            id="venue-brand"
                            v-model="form.brand_id"
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                        >
                            <option
                                v-for="brand in props.brands"
                                :key="brand.id"
                                :value="brand.id"
                            >
                                {{ brand.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.brand_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="venue-name">{{ $t('Name') }}</Label>
                        <Input id="venue-name" v-model="form.name" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="venue-address1">{{
                            $t('Street and number')
                        }}</Label>
                        <Input
                            id="venue-address1"
                            v-model="form.addressLine1"
                        />
                        <InputError :message="form.errors.addressLine1" />
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div class="grid gap-2">
                            <Label for="venue-postal">{{
                                $t('Postal code')
                            }}</Label>
                            <Input
                                id="venue-postal"
                                v-model="form.postalCode"
                            />
                            <InputError :message="form.errors.postalCode" />
                        </div>
                        <div class="col-span-2 grid gap-2">
                            <Label for="venue-city">{{ $t('City') }}</Label>
                            <Input id="venue-city" v-model="form.city" />
                            <InputError :message="form.errors.city" />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="venue-country">{{
                            $t('Country code')
                        }}</Label>
                        <Input
                            id="venue-country"
                            v-model="form.countryCode"
                            maxlength="2"
                            class="w-24"
                        />
                        <InputError :message="form.errors.countryCode" />
                    </div>
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Create') }}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
