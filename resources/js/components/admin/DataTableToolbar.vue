<script setup lang="ts">
import { Search } from '@lucide/vue';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { DataTableFilterDef } from '@/composables/useDataTable';
import type { SelectionChip } from '@/lib/selectionFilters';

/**
 * Toolbar idiom for operator-console data tables (ADR-0029): search, the
 * list's declared filters and the per-page selector, with a slot for
 * page-specific actions (e.g. a "Create" button). Ported concept from
 * LanCore's per-page table toolbar.
 */
withDefaults(
    defineProps<{
        search?: string;
        /** false for a list that has no search box (a card grid, say). */
        showSearch?: boolean;
        /** false for a list that is not paginated. */
        showPerPage?: boolean;
        perPage?: number;
        perPageOptions?: number[];
        searchPlaceholder?: string;
        filters?: DataTableFilterDef[];
        /** Brand/event filters that differ from the console selection (D-SEL-03). */
        chips?: SelectionChip[];
    }>(),
    {
        search: '',
        showSearch: true,
        showPerPage: true,
        perPage: 15,
        perPageOptions: () => [10, 15, 25, 50, 100],
        searchPlaceholder: undefined,
        filters: () => [],
        chips: () => [],
    },
);

const emit = defineEmits<{
    (e: 'update:search', value: string): void;
    (e: 'update:perPage', value: number): void;
    (e: 'update:filter', name: string, value: string | null): void;
    (e: 'reset', name: 'brand' | 'event'): void;
}>();

/** Sentinel for the "All …" option; never leaves this component. */
const ALL = '__all__';
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="flex flex-wrap items-center gap-2">
            <div v-if="showSearch" class="relative min-w-48 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted"
                />
                <Input
                    :model-value="search"
                    :placeholder="searchPlaceholder ?? $t('Search…')"
                    class="pl-8"
                    @update:model-value="
                        (value) => emit('update:search', String(value))
                    "
                />
            </div>

            <div
                v-for="filter in filters"
                :key="filter.name"
                class="flex items-center gap-2"
            >
                <label :for="`filter-${filter.name}`" class="sr-only">
                    {{ filter.label }}
                </label>
                <Select
                    :model-value="
                        filter.value == null ||
                        filter.value === filter.clearValue
                            ? ALL
                            : filter.value
                    "
                    @update:model-value="
                        (value) =>
                            emit(
                                'update:filter',
                                filter.name,
                                value === ALL
                                    ? (filter.clearValue ?? null)
                                    : String(value),
                            )
                    "
                >
                    <SelectTrigger :id="`filter-${filter.name}`" class="w-44">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <!--
                        The label as the page gave it, never lowercased: a
                        German noun keeps its capital ("Alle Bestellungen").
                    -->
                        <SelectItem :value="ALL">
                            {{ $t('All :label', { label: filter.label }) }}
                        </SelectItem>
                        <SelectItem
                            v-for="option in filter.options"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <label v-if="showPerPage" for="per-page" class="sr-only">{{
                $t('Rows per page')
            }}</label>
            <Select
                v-if="showPerPage"
                :model-value="String(perPage)"
                @update:model-value="
                    (value) => emit('update:perPage', Number(value))
                "
            >
                <SelectTrigger id="per-page" class="w-28">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="n in perPageOptions"
                        :key="n"
                        :value="String(n)"
                    >
                        {{ $t(':count / page', { count: String(n) }) }}
                    </SelectItem>
                </SelectContent>
            </Select>

            <slot name="actions" />
        </div>

        <div v-if="chips?.length" class="flex flex-wrap gap-2">
            <span
                v-for="chip in chips"
                :key="chip.name"
                class="inline-flex items-center gap-2 rounded-controls-pill edge-controls border-border bg-surface-muted px-3 py-1 text-xs"
            >
                {{
                    chip.name === 'brand'
                        ? $t('Brand: :current (differs from :selected)', {
                              current: chip.currentLabel,
                              selected: chip.selectedLabel,
                          })
                        : $t('Event: :current (differs from :selected)', {
                              current: chip.currentLabel,
                              selected: chip.selectedLabel,
                          })
                }}
                <button
                    type="button"
                    class="underline decoration-border underline-offset-4 hover:decoration-current"
                    @click="emit('reset', chip.name)"
                >
                    {{ $t('reset') }}
                </button>
            </span>
        </div>
    </div>
</template>
