<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, onMounted, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    edit as editType,
    index as typesIndex,
    store as storeType,
} from '@/routes/admin/registration-types';
import {
    approvalLabel,
    confirmationGateLabel,
    priceDisplayLabel,
    settlementAxisLabel,
    settlementLabel,
    taxClassLabel,
    visibilityLabel,
} from '../../../lib/labels';
import {
    settlementAxisOf,
    settlementForAxis,
} from '../../../lib/paymentMethods';
import type { SettlementAxis } from '../../../lib/paymentMethods';

/**
 * The offer, listed by its axes (ADR-0005): four independent settings that
 * turn one model into a visitor ticket, an exhibitor package, a speaker
 * invitation or a crew slot. The list shows all four, because a type's name
 * says nothing about how it behaves.
 *
 * Creation asks only for the identity of the type — event, name and the axes.
 * Grants, price and quotas are the editor's job on the next screen, where
 * there is room to explain what they mean.
 */
type TypeRow = {
    id: string;
    name: string;
    eventName: string;
    eventPageUrl: string | null;
    visibility: string;
    approval: string;
    settlement: string;
    confirmationGate: string;
    price: string | null;
    registrations: number;
};

interface PaginatedTypes {
    data: TypeRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    types: PaginatedTypes;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    options: Record<string, string[]>;
    filters: DataTableFilters & { brand: string | null; event: string | null };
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
    () => typesIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection. The event
// options are the brand filter's events (all of them while it is cleared).
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: () =>
            props.events.filter(
                (event) =>
                    props.filters.brand === null ||
                    event.brandId === props.filters.brand,
            ),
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
    currentPage: props.types.current_page,
    lastPage: props.types.last_page,
    total: props.types.total,
    from: props.types.from,
    to: props.types.to,
}));

const columns = [
    col.primary<TypeRow>('name', {
        label: trans('Name'),
        href: (row) => editType(row.id),
        sortable: true,
    }),
    col.link<TypeRow>('eventName', {
        label: trans('Offered on'),
        sortable: true,
        sortKey: 'event',
        href: (row) => row.eventPageUrl,
        external: true,
        text: (row) =>
            row.eventPageUrl === null
                ? row.eventName
                : trans(':event event page', { event: row.eventName }),
    }),
    col.custom<TypeRow>('axes', {
        label: trans('Axes'),
        cell: (row) =>
            h(
                'div',
                { class: 'flex flex-wrap gap-1' },
                [
                    visibilityLabel(row.visibility),
                    approvalLabel(row.approval),
                    settlementLabel(row.settlement),
                    confirmationGateLabel(row.confirmationGate),
                ].map((label) => h(Badge, { variant: 'outline' }, () => label)),
            ),
    }),
    col.money<TypeRow>('price', {
        label: trans('Net price'),
    }),
    col.custom<TypeRow>('registrations', {
        label: trans('Registrations'),
        align: 'right',
        cell: (row) =>
            h('div', { class: 'flex flex-col items-end' }, [
                h('span', { class: 'tabular-nums' }, String(row.registrations)),
                row.registrations > 0
                    ? h(
                          'span',
                          { class: 'text-xs text-warning' },
                          trans('terms frozen'),
                      )
                    : null,
            ]),
    }),
];

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    eventId: '',
    name: '',
    visibility: 'public',
    approval: 'none',
    settlement: 'free',
    confirmationGate: 'on_submit',
    termsDays: 14,
    grants: [] as Konventix.Registration.Data.GrantData[],
    priceDeclaration: null as {
        unitAmountNet: string;
        taxClass: string;
        display: string;
    } | null,
});

/**
 * A priced settlement needs a price declaration (ADR-0017), and the server
 * refuses the pair without one — so the fields appear here rather than
 * letting someone save into an error they cannot fix on this screen.
 */
const needsPrice = computed(() => settlementAxisOf(form.settlement) === 'paid');

watch(needsPrice, (priced) => {
    form.priceDeclaration = priced
        ? { unitAmountNet: '0.00', taxClass: 'standard', display: 'net' }
        : null;
});

/** Only the chosen brand's events — a type belongs to one event of one brand. */
const eventsForBrand = computed(() =>
    props.events.filter((event) => event.brandId === form.brand_id),
);

/**
 * `?create=1&event=<id>` (the event desk's "New registration type") opens the
 * create dialog with that event and its brand preselected. `create` leaves
 * the URL afterwards so a reload does not open the dialog again.
 */
onMounted(() => {
    const params = new URLSearchParams(window.location.search);

    if (params.get('create') !== '1') {
        return;
    }

    const event = props.events.find((e) => e.id === params.get('event'));

    if (event !== undefined) {
        form.brand_id = event.brandId;
        form.eventId = event.id;
    }

    open.value = true;
    params.delete('create');
    const query = params.toString();
    window.history.replaceState(
        window.history.state,
        '',
        window.location.pathname + (query === '' ? '' : `?${query}`),
    );
});

function submit(): void {
    form.post(storeType().url, {
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}
</script>

<template>
    <Head :title="$t('Registration types')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Registration types')"
            :description="
                $t(
                    'The offer: visibility, approval, settlement and confirmation gate',
                )
            "
        />

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Types are offered on their event’s own public page, never in the shop, and only while their visibility is public.',
                )
            }}
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="selectionDefs"
            :chips="chips"
            :search-placeholder="$t('Search types…')"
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
                            {{ $t('New type') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{{
                                $t('Create registration type')
                            }}</DialogTitle>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="submit"
                        >
                            <div class="grid gap-2">
                                <Label for="type-brand">{{
                                    $t('Brand')
                                }}</Label>
                                <NativeSelect
                                    id="type-brand"
                                    v-model="form.brand_id"
                                >
                                    <option
                                        v-for="brand in props.brands"
                                        :key="brand.id"
                                        :value="brand.id"
                                    >
                                        {{ brand.name }}
                                    </option>
                                </NativeSelect>
                                <InputError :message="form.errors.brand_id" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="type-event">{{
                                    $t('Event')
                                }}</Label>
                                <NativeSelect
                                    id="type-event"
                                    v-model="form.eventId"
                                >
                                    <option value="" disabled>
                                        {{ $t('Choose an event') }}
                                    </option>
                                    <option
                                        v-for="event in eventsForBrand"
                                        :key="event.id"
                                        :value="event.id"
                                    >
                                        {{ event.name }}
                                    </option>
                                </NativeSelect>
                                <InputError :message="form.errors.eventId" />
                            </div>

                            <div class="grid gap-2">
                                <Label for="type-name">{{ $t('Name') }}</Label>
                                <Input id="type-name" v-model="form.name" />
                                <InputError :message="form.errors.name" />
                            </div>

                            <div class="grid grid-cols-2 gap-4">
                                <div class="grid gap-2">
                                    <Label for="type-visibility">
                                        {{ $t('Visibility') }}
                                    </Label>
                                    <NativeSelect
                                        id="type-visibility"
                                        v-model="form.visibility"
                                    >
                                        <option
                                            v-for="value in props.options
                                                .visibility"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ visibilityLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                    <InputError
                                        :message="form.errors.visibility"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="type-approval">{{
                                        $t('Approval')
                                    }}</Label>
                                    <NativeSelect
                                        id="type-approval"
                                        v-model="form.approval"
                                    >
                                        <option
                                            v-for="value in props.options
                                                .approval"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ approvalLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                    <InputError
                                        :message="form.errors.approval"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="type-settlement">
                                        {{ $t('Settlement') }}
                                    </Label>
                                    <NativeSelect
                                        id="type-settlement"
                                        v-model="form.settlement"
                                        :aria-describedby="
                                            needsPrice
                                                ? 'type-settlement-hint'
                                                : undefined
                                        "
                                    >
                                        <option
                                            v-for="value in props.options
                                                .settlementAxis"
                                            :key="value"
                                            :value="
                                                settlementForAxis(
                                                    value as SettlementAxis,
                                                )
                                            "
                                        >
                                            {{ settlementAxisLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                    <p
                                        v-if="needsPrice"
                                        id="type-settlement-hint"
                                        class="text-xs text-text-muted"
                                    >
                                        {{
                                            $t(
                                                'Every method the brand offers until you choose the payment methods on the next screen.',
                                            )
                                        }}
                                    </p>
                                    <InputError
                                        :message="form.errors.settlement"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="type-gate">
                                        {{ $t('Confirmation gate') }}
                                    </Label>
                                    <NativeSelect
                                        id="type-gate"
                                        v-model="form.confirmationGate"
                                    >
                                        <option
                                            v-for="value in props.options
                                                .confirmationGate"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ confirmationGateLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                    <InputError
                                        :message="form.errors.confirmationGate"
                                    />
                                </div>
                            </div>

                            <div
                                v-if="form.priceDeclaration"
                                class="grid grid-cols-1 gap-4 rounded-md border border-border p-3 sm:grid-cols-3"
                            >
                                <div class="grid gap-2">
                                    <Label for="type-price">{{
                                        $t('Net price')
                                    }}</Label>
                                    <Input
                                        id="type-price"
                                        v-model="
                                            form.priceDeclaration.unitAmountNet
                                        "
                                        :placeholder="'250.00'"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="type-tax">{{
                                        $t('Tax class')
                                    }}</Label>
                                    <NativeSelect
                                        id="type-tax"
                                        v-model="form.priceDeclaration.taxClass"
                                    >
                                        <option
                                            v-for="value in props.options
                                                .taxClass"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ taxClassLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                </div>
                                <div class="grid gap-2">
                                    <Label for="type-display">{{
                                        $t('Display')
                                    }}</Label>
                                    <NativeSelect
                                        id="type-display"
                                        v-model="form.priceDeclaration.display"
                                    >
                                        <option
                                            v-for="value in props.options
                                                .priceDisplay"
                                            :key="value"
                                            :value="value"
                                        >
                                            {{ priceDisplayLabel(value) }}
                                        </option>
                                    </NativeSelect>
                                </div>
                                <InputError
                                    class="col-span-3"
                                    :message="form.errors.priceDeclaration"
                                />
                            </div>

                            <p class="text-sm text-text-muted">
                                {{
                                    $t(
                                        'Grants and quotas come next, on the type’s own screen.',
                                    )
                                }}
                            </p>

                            <Button type="submit" :disabled="form.processing">
                                {{ $t('Create') }}
                            </Button>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="registration-types-table"
            :columns="columns"
            :data="props.types.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('types')"
            :empty="{ message: $t('No registration types yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
