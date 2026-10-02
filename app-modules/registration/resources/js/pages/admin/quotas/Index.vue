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
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    index as quotasIndex,
    store as storeQuota,
    update as updateQuota,
} from '@/routes/admin/quotas';

/**
 * Quotas are a standalone entity shared by several registration types
 * (ADR-0005), so they get their own screen and the list names the types
 * drawing on each one — "how many places are left" only means something
 * together with "for whom".
 *
 * `consumed` is never editable here: the registration Actions move it under a
 * row lock. Capacity is the lever an organizer has, and the server refuses to
 * cut it below what is already taken.
 *
 * `resourceTypeId` (design §12b, #282) links a quota to a Resources seat
 * category as its ceiling: blocking or reserving a place in that category
 * now consumes a unit here exactly as a sale would. `categoriesByBrand`
 * comes from Resources' `registration.quota-form.categories` slot — this
 * page never queries `resource_types` itself (ADR-0004).
 */
type QuotaRow = {
    id: string;
    name: string;
    brandId: string;
    brandName: string;
    resourceTypeId: string | null;
    categoryName: string | null;
    capacity: number;
    consumed: number;
    remaining: number;
    typeNames: string[];
};

type CategoryOption = {
    id: string;
    name: string;
    eventName: string | null;
};

interface PaginatedQuotas {
    data: QuotaRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    quotas: PaginatedQuotas;
    brands: { id: string; name: string }[];
    categoriesByBrand: Record<string, CategoryOption[]>;
    filters: DataTableFilters & { brand: string | null };
}>();

function categoryLabel(category: CategoryOption): string {
    return category.eventName
        ? `${category.name} (${category.eventName})`
        : category.name;
}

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
    () => quotasIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection. Quotas carry
// no event, so there is no event filter.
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
    currentPage: props.quotas.current_page,
    lastPage: props.quotas.last_page,
    total: props.quotas.total,
    from: props.quotas.from,
    to: props.quotas.to,
}));

const createOpen = ref(false);

const createForm = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    name: '',
    capacity: 100,
    resourceTypeId: null as string | null,
});

const createCategories = computed<CategoryOption[]>(
    () => props.categoriesByBrand[createForm.brand_id] ?? [],
);

function create(): void {
    createForm.post(storeQuota().url, {
        preserveScroll: true,
        onSuccess: () => {
            createForm.reset();
            createOpen.value = false;
        },
    });
}

const editing = ref<QuotaRow | null>(null);

const editForm = useForm({
    name: '',
    capacity: 0,
    resourceTypeId: null as string | null,
});

const editCategories = computed<CategoryOption[]>(() =>
    editing.value === null
        ? []
        : (props.categoriesByBrand[editing.value.brandId] ?? []),
);

function startEdit(quota: QuotaRow): void {
    editing.value = quota;
    editForm.defaults({
        name: quota.name,
        capacity: quota.capacity,
        resourceTypeId: quota.resourceTypeId,
    });
    editForm.reset();
    editForm.clearErrors();
}

function saveEdit(): void {
    if (editing.value === null) {
        return;
    }

    editForm.put(updateQuota(editing.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = null;
        },
    });
}

const columns = [
    // The edit surface is the dialog, not a page, so the name is a button
    // that reads as the table's links do (D-TBL-03) and opens it.
    col.custom<QuotaRow>('name', {
        label: trans('Name'),
        sortable: true,
        cell: (row) =>
            h('div', { class: 'flex flex-col' }, [
                h(
                    'button',
                    {
                        type: 'button',
                        class: 'self-start rounded-controls font-medium text-text underline decoration-border decoration-1 underline-offset-4 transition-colors hover:decoration-current focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                        onClick: () => startEdit(row),
                    },
                    row.name,
                ),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    row.typeNames.length > 0
                        ? row.typeNames.join(', ')
                        : trans('No type draws on this quota'),
                ),
            ]),
    }),
    col.text<QuotaRow>('brandName', { label: trans('Brand'), muted: true }),
    col.text<QuotaRow>('categoryName', {
        label: trans('Category'),
        muted: true,
    }),
    col.number<QuotaRow>('capacity', {
        label: trans('Capacity'),
        sortable: true,
    }),
    col.number<QuotaRow>('consumed', {
        label: trans('Taken'),
        sortable: true,
    }),
    col.custom<QuotaRow>('remaining', {
        label: trans('Left'),
        align: 'right',
        cell: (row) =>
            h(
                'span',
                {
                    class: [
                        'font-medium tabular-nums',
                        row.remaining === 0 ? 'text-danger' : 'text-success',
                    ],
                },
                String(row.remaining),
            ),
    }),
];
</script>

<template>
    <Head :title="$t('Quotas')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Quotas')"
            :description="
                $t('Shared capacity pools the registration types draw on')
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="selectionDefs"
            :chips="chips"
            :search-placeholder="$t('Search quotas…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Dialog v-model:open="createOpen">
                    <DialogTrigger as-child>
                        <Button>
                            <Plus class="size-4" />
                            {{ $t('New quota') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{{ $t('Create quota') }}</DialogTitle>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="create"
                        >
                            <div class="grid gap-2">
                                <Label for="quota-brand">{{
                                    $t('Brand')
                                }}</Label>
                                <select
                                    id="quota-brand"
                                    v-model="createForm.brand_id"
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
                                <InputError
                                    :message="createForm.errors.brand_id"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="quota-name">{{ $t('Name') }}</Label>
                                <Input
                                    id="quota-name"
                                    v-model="createForm.name"
                                />
                                <InputError :message="createForm.errors.name" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="quota-category">{{
                                    $t('Category')
                                }}</Label>
                                <select
                                    id="quota-category"
                                    v-model="createForm.resourceTypeId"
                                    class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                                >
                                    <option :value="null">
                                        {{ $t('No category — a plain quota') }}
                                    </option>
                                    <option
                                        v-for="category in createCategories"
                                        :key="category.id"
                                        :value="category.id"
                                    >
                                        {{ categoryLabel(category) }}
                                    </option>
                                </select>
                                <InputError
                                    :message="createForm.errors.resourceTypeId"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="quota-capacity">{{
                                    $t('Capacity')
                                }}</Label>
                                <Input
                                    id="quota-capacity"
                                    v-model.number="createForm.capacity"
                                    type="number"
                                    min="0"
                                />
                                <InputError
                                    :message="createForm.errors.capacity"
                                />
                            </div>
                            <Button
                                type="submit"
                                :disabled="createForm.processing"
                            >
                                {{ $t('Create') }}
                            </Button>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="quotas-table"
            :columns="columns"
            :data="props.quotas.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('quotas')"
            :empty="{ message: $t('No quotas yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <Dialog
            :open="editing !== null"
            @update:open="(open) => !open && (editing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        $t('Edit :name', { name: editing?.name ?? '' })
                    }}</DialogTitle>
                </DialogHeader>
                <form class="flex flex-col gap-4" @submit.prevent="saveEdit">
                    <div class="grid gap-2">
                        <Label for="edit-quota-name">{{ $t('Name') }}</Label>
                        <Input id="edit-quota-name" v-model="editForm.name" />
                        <InputError :message="editForm.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-quota-category">{{
                            $t('Category')
                        }}</Label>
                        <select
                            id="edit-quota-category"
                            v-model="editForm.resourceTypeId"
                            class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                        >
                            <option :value="null">
                                {{ $t('No category — a plain quota') }}
                            </option>
                            <option
                                v-for="category in editCategories"
                                :key="category.id"
                                :value="category.id"
                            >
                                {{ categoryLabel(category) }}
                            </option>
                        </select>
                        <InputError :message="editForm.errors.resourceTypeId" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-quota-capacity">{{
                            $t('Capacity')
                        }}</Label>
                        <Input
                            id="edit-quota-capacity"
                            v-model.number="editForm.capacity"
                            type="number"
                            :min="editing?.consumed ?? 0"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $tChoice(
                                    '{1} :count place is already taken and cannot be given back by lowering this.|[0,*] :count places are already taken and cannot be given back by lowering this.',
                                    editing?.consumed ?? 0,
                                )
                            }}
                        </p>
                        <InputError :message="editForm.errors.capacity" />
                    </div>
                    <Button type="submit" :disabled="editForm.processing">
                        {{ $t('Save') }}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
