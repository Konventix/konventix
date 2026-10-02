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
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    edit as editCondition,
    index as conditionsIndex,
    store as storeCondition,
} from '@/routes/admin/entry-conditions';
import { verificationLabel } from '../../../lib/labels';

/**
 * What a reduced fare rests on (ADR-0066 §9.1): the catalogue of conditions
 * a brand may hang on its registration types.
 *
 * Creation asks for the identity of the condition — brand, key, name and the
 * sentence. Everything that needs explaining (the document hint, how it is
 * verified, the live preview of the checkbox) is the editor's job on the
 * next screen, the same split the registration types make.
 *
 * There is no delete. A condition is archived, and archived rows are hidden
 * unless asked for: every declaration that ever named one stays readable.
 */
type ConditionRow = {
    id: string;
    brandName: string;
    key: string;
    name: string;
    assertionText: string;
    verification: string;
    archived: boolean;
    types: number;
};

interface PaginatedConditions {
    data: ConditionRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    conditions: PaginatedConditions;
    brands: { id: string; name: string }[];
    /** The brand filter's events, from Registration's own read model. */
    events: { id: string; name: string }[];
    options: Record<string, string[]>;
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
        archived: string | null;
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
    () => conditionsIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection. A condition
// without an event applies to all of its brand's events, so it stays listed
// under an event filter.
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: () => props.events,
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
        name: 'archived',
        label: trans('Archived'),
        value: props.filters.archived,
        options: [{ value: 'yes', label: trans('Show archived') }],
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
    currentPage: props.conditions.current_page,
    lastPage: props.conditions.last_page,
    total: props.conditions.total,
    from: props.conditions.from,
    to: props.conditions.to,
}));

const columns = [
    col.primary<ConditionRow>('name', {
        label: trans('Name'),
        href: (row) => editCondition(row.id),
        sortable: true,
        sub: (row) => row.brandName,
    }),
    col.text<ConditionRow>('key', {
        label: trans('Key'),
        sortable: true,
        mono: true,
    }),
    col.text<ConditionRow>('assertionText', {
        label: trans('What the registrant confirms'),
        muted: true,
    }),
    col.badge<ConditionRow>('verification', {
        label: trans('Verification'),
        sortable: true,
        variant: () => 'outline',
        text: (row) => verificationLabel(row.verification),
    }),
    col.custom<ConditionRow>('types', {
        label: trans('On types'),
        align: 'right',
        cell: (row) =>
            h('div', { class: 'flex flex-col items-end' }, [
                h('span', { class: 'tabular-nums' }, String(row.types)),
                row.archived
                    ? h(
                          'span',
                          { class: 'text-xs text-warning' },
                          trans('archived'),
                      )
                    : null,
            ]),
    }),
];

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    eventId: null as string | null,
    key: '',
    name: '',
    description: null as string | null,
    assertionText: '',
    documentHint: null as string | null,
    verification: 'self_declared',
});

function submit(): void {
    form.post(storeCondition().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}
</script>

<template>
    <Head :title="$t('Entry conditions')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Entry conditions')"
            :description="
                $t(
                    'What a reduced fare rests on: the sentence a registrant confirms, and the document the door asks for',
                )
            "
        />

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'A condition is written once per brand and reused on as many registration types as you like. It is archived, never deleted — every declaration that ever named it stays readable.',
                )
            }}
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search name or key…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Dialog v-model:open="open">
                    <DialogTrigger as-child>
                        <Button>
                            <Plus class="size-4" />
                            {{ $t('New condition') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent class="max-h-[85vh] overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>{{
                                $t('Create entry condition')
                            }}</DialogTitle>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="submit"
                        >
                            <div class="grid gap-2">
                                <Label for="condition-brand">{{
                                    $t('Brand')
                                }}</Label>
                                <select
                                    id="condition-brand"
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
                                <Label for="condition-key">{{
                                    $t('Key')
                                }}</Label>
                                <Input id="condition-key" v-model="form.key" />
                                <p class="text-xs text-text-muted">
                                    {{
                                        $t(
                                            'It travels to the door and onto the ticket, so keep it stable. Lower case, words joined by hyphens, for example:',
                                        )
                                    }}
                                    <code>{{ 'student' }}</code>
                                </p>
                                <InputError :message="form.errors.key" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="condition-name">{{
                                    $t('Name')
                                }}</Label>
                                <Input
                                    id="condition-name"
                                    v-model="form.name"
                                    :placeholder="$t('Student ticket')"
                                />
                                <InputError :message="form.errors.name" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="condition-assertion">
                                    {{ $t('What the registrant confirms') }}
                                </Label>
                                <textarea
                                    id="condition-assertion"
                                    v-model="form.assertionText"
                                    rows="3"
                                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                                    :placeholder="
                                        $t(
                                            'I confirm that I am enrolled as a student and will present a valid student ID at the door.',
                                        )
                                    "
                                />
                                <InputError
                                    :message="form.errors.assertionText"
                                />
                            </div>

                            <div class="grid gap-2">
                                <Label for="condition-verification">
                                    {{ $t('Verification') }}
                                </Label>
                                <select
                                    id="condition-verification"
                                    v-model="form.verification"
                                    class="h-9 rounded-md border border-border bg-surface px-3 text-sm"
                                >
                                    <option
                                        v-for="value in props.options
                                            .verification"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ verificationLabel(value) }}
                                    </option>
                                </select>
                                <InputError
                                    :message="form.errors.verification"
                                />
                            </div>

                            <div class="flex justify-end">
                                <Button
                                    type="submit"
                                    :disabled="form.processing"
                                >
                                    {{ $t('Create') }}
                                </Button>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="entry-conditions-table"
            :columns="columns"
            :data="props.conditions.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('entry conditions')"
            :empty="{ message: $t('No entry conditions yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
