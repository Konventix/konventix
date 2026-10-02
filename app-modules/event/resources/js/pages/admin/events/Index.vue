<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { seedSelectionFilter, useDataTable } from '@/composables/useDataTable';
import {
    index as eventsIndex,
    show as showEvent,
    store as storeEvent,
} from '@/routes/admin/events';
import { eventStateLabel } from '../../../lib/labels';

type EventRow = {
    id: string;
    name: string;
    slug: string;
    state: string;
    startsAt: string;
    timezone: string;
};

interface PaginatedEvents {
    data: EventRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    events: PaginatedEvents;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & { brand: string | null };
}>();

const selection = useConsoleSelection();

// `seedSelectionFilter` carries a cleared filter forward as `all` — but only
// when the shell has a pick to have cleared.
const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => eventsIndex().url, {
        ...props.filters,
        brand: seedSelectionFilter(
            props.filters.brand,
            selection.value?.brandId,
        ),
    });

/**
 * Brand only: this list is what the console's event selector points into, so
 * the event half of the selection deliberately does not apply. `clearValue:
 * 'all'` makes "All brands" survive the next visit.
 */
const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
        clearValue: 'all',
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
    currentPage: props.events.current_page,
    lastPage: props.events.last_page,
    total: props.events.total,
    from: props.events.from,
    to: props.events.to,
}));

const stateVariants: Record<string, BadgeVariants['variant']> = {
    draft: 'outline',
    announced: 'secondary',
    published: 'secondary',
    running: 'secondary',
    concluded: 'outline',
    archived: 'outline',
    cancelled: 'destructive',
};

const columns = computed(() => [
    col.primary<EventRow>('name', {
        label: trans('Name'),
        href: (row) => showEvent(row.id),
        sortable: true,
        sub: (row) => row.slug,
    }),
    col.text<EventRow>('slug', {
        label: trans('Slug'),
        muted: true,
        sortable: true,
        priority: 'low',
    }),
    col.badge<EventRow>('state', {
        label: trans('State'),
        sortable: true,
        variant: (row) => stateVariants[row.state] ?? 'outline',
        text: (row) => eventStateLabel(row.state),
    }),
    // ADR-0027: the organizer's wall clock plus a zone label, printed as
    // promised, never converted to the reader's zone.
    col.custom<EventRow>('startsAt', {
        label: trans('Starts'),
        sortable: true,
        sortKey: 'starts_at',
        cell: (row) =>
            h('span', { class: 'text-text-muted' }, [
                `${row.startsAt} `,
                h('span', { class: 'text-xs' }, `(${row.timezone})`),
            ]),
    }),
]);

const open = ref(false);

const form = useForm({
    brand_id: props.brands[0]?.id ?? '',
    name: '',
    slug: '',
    description: null as string | null,
    startsAt: '',
    endsAt: '',
    timezone: 'Europe/Berlin',
    visibility: 'public',
    reentryPolicy: 'unlimited',
    predecessorEventId: null as string | null,
    days: [] as { date: string; label: string | null }[],
});

function submit(): void {
    form.post(storeEvent().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}
</script>

<template>
    <!--
    datetime-raw: row.original.startsAt
    datetime-raw: row.original.endsAt
    An event time is the organizer's wall clock plus a zone label (ADR-0027),
    not an instant: it is printed exactly as promised and must not be
    converted to the reader's own zone.
-->
    <Head :title="$t('Events')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Events')"
            :description="$t('Every event across its lifecycle')"
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search events…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <Dialog v-model:open="open">
                    <DialogTrigger as-child>
                        <Button>
                            <Plus class="size-4" />
                            {{ $t('New event') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent class="max-h-[85vh] overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>{{ $t('Create event') }}</DialogTitle>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="submit"
                        >
                            <div class="grid gap-2">
                                <Label for="event-brand">{{
                                    $t('Brand')
                                }}</Label>
                                <Select v-model="form.brand_id">
                                    <SelectTrigger id="event-brand">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="brand in props.brands"
                                            :key="brand.id"
                                            :value="brand.id"
                                        >
                                            {{ brand.name }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError :message="form.errors.brand_id" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="event-name">{{ $t('Name') }}</Label>
                                <Input id="event-name" v-model="form.name" />
                                <InputError :message="form.errors.name" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="event-slug">{{ $t('Slug') }}</Label>
                                <Input id="event-slug" v-model="form.slug" />
                                <InputError :message="form.errors.slug" />
                            </div>
                            <div class="grid grid-cols-2 gap-2">
                                <div class="grid gap-2">
                                    <Label for="event-starts">{{
                                        $t('Starts (local)')
                                    }}</Label>
                                    <Input
                                        id="event-starts"
                                        v-model="form.startsAt"
                                        :placeholder="'2027-05-14 18:00:00'"
                                    />
                                    <InputError
                                        :message="form.errors.startsAt"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="event-ends">{{
                                        $t('Ends (local)')
                                    }}</Label>
                                    <Input
                                        id="event-ends"
                                        v-model="form.endsAt"
                                        :placeholder="'2027-05-16 14:00:00'"
                                    />
                                    <InputError :message="form.errors.endsAt" />
                                </div>
                            </div>
                            <div class="grid gap-2">
                                <Label for="event-tz">{{
                                    $t('Timezone')
                                }}</Label>
                                <Input id="event-tz" v-model="form.timezone" />
                                <InputError :message="form.errors.timezone" />
                            </div>
                            <Button type="submit" :disabled="form.processing">
                                {{ $t('Create') }}
                            </Button>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="events-table"
            :columns="columns"
            :data="props.events.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('events')"
            :empty="{ message: $t('No events yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
