<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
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
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as categoriesIndex,
    store as createCategory,
} from '@/routes/admin/product-categories';
import { categoryColumns } from './columns';
import type { CategoryRow } from './columns';

/**
 * The shop's categories (F5a, D-COM-33): a brand's own headings, listed by
 * position. Created here with just a name, a slug and a position; the
 * description and the default pre-order deadline are set on the editor this
 * redirects to — the same split the products' "New product" dialog makes.
 */
interface PaginatedCategories {
    data: CategoryRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    categories: PaginatedCategories;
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
    () => categoriesIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

const {
    selectionDefs: filterDefs,
    chips,
    onFilterChange,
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

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.categories.current_page,
    lastPage: props.categories.last_page,
    total: props.categories.total,
    from: props.categories.from,
    to: props.categories.to,
}));

const columns = categoryColumns();

const open = ref(false);

const form = useForm<{
    name: string;
    slug: string;
    position: number;
    description: string | null;
    defaultPreOrderDeadlineAt: string | null;
}>({
    name: '',
    slug: '',
    position: 0,
    description: null,
    defaultPreOrderDeadlineAt: null,
});

useUnsavedChanges(() => open.value && form.isDirty);

function submit(): void {
    form.post(createCategory().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}

// `brand` is not one of this form's own fields — the server reports "pick a
// brand first" under a key the form's type does not know.
const brandError = computed(
    () => (form.errors as Record<string, string>).brand,
);
</script>

<template>
    <Head :title="$t('Product categories')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Product categories')"
            :description="
                $t(
                    'The headings the shop groups its products under, in the order set here',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search name or slug…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Dialog
                    :open="open"
                    @update:open="
                        (value: boolean) => {
                            open = value;
                            if (!value) {
                                form.reset();
                            }
                        }
                    "
                >
                    <DialogTrigger as-child>
                        <Button :disabled="!selection?.brandId">
                            <Plus class="size-4" />
                            {{ $t('New category') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{{
                                $t('Create category')
                            }}</DialogTitle>
                            <DialogDescription>
                                {{
                                    $t(
                                        'The description and the default pre-order deadline are set on the next screen.',
                                    )
                                }}
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="submit"
                        >
                            <InputError :message="brandError" />
                            <div class="grid gap-2">
                                <Label for="category-name">{{
                                    $t('Name')
                                }}</Label>
                                <Input id="category-name" v-model="form.name" />
                                <InputError :message="form.errors.name" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="category-slug">{{
                                    $t('Slug')
                                }}</Label>
                                <Input id="category-slug" v-model="form.slug" />
                                <InputError :message="form.errors.slug" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="category-position">{{
                                    $t('Sort position')
                                }}</Label>
                                <Input
                                    id="category-position"
                                    v-model.number="form.position"
                                    type="number"
                                    min="0"
                                />
                                <InputError :message="form.errors.position" />
                            </div>
                            <div class="flex items-center gap-3">
                                <Button
                                    type="submit"
                                    :disabled="form.processing"
                                >
                                    {{ $t('Create') }}
                                </Button>
                                <span
                                    v-if="form.isDirty"
                                    role="status"
                                    class="text-sm text-warning"
                                >
                                    {{ $t('Unsaved changes') }}
                                </span>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <p
            v-if="!selection?.brandId"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('Pick a brand in the console shell to add a category.') }}
        </p>

        <DataTable
            data-test="categories-table"
            :columns="columns"
            :data="categories.data"
            :sorting="sorting"
            :row-count="categories.total"
            :pagination="pagination"
            :get-row-id="(row: CategoryRow) => row.id"
            :items-label="$t('categories')"
            :empty="{ message: $t('No categories found.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
