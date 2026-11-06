<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    index as indexRules,
    update as updateRule,
} from '@/routes/admin/retention';
import RetentionRuleDialog from '../../../components/admin/retention/RetentionRuleDialog.vue';

/**
 * How long each category of data may be kept.
 *
 * The row shows the cutoff a rule currently implies, not only its period:
 * "36 months" and "everything before 2023-08-17" are the same fact, and only
 * one of them can be checked at a glance against what is actually in the
 * database.
 *
 * Nothing here deletes anything. Compliance publishes the rule; the module
 * that holds the data acts on it when the sweep signals.
 */
type RuleRow = Konventix.Compliance.Data.RetentionRuleRowData;

const props = defineProps<{
    rules: RuleRow[];
    brands: { id: string; name: string }[];
    /** False for a brand user: operator-wide rules are read-only for them (#370). */
    canManageOperatorWide: boolean;
    filters: { brand: string | null };
    clockStarts: Konventix.Compliance.Enums.RetentionClockStart[];
    /** Only the categories a module discharges (#698), each with its clock. */
    categories: Konventix.Compliance.Data.RetentionCategoryOptionData[];
    clocks: number;
}>();

const selection = useConsoleSelection();

const { filters, setFilter, navigate } = useDataTable(
    () => indexRules().url,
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

function toggleActive(rule: RuleRow): void {
    useForm({
        brand_id: rule.brandId,
        data_category: rule.dataCategory,
        retention_months: rule.retentionMonths,
        clock_start: rule.clockStart,
        description: rule.description,
        active: !rule.active,
    }).put(updateRule(rule.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Retention')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Retention')"
            :description="
                $t(
                    'How long each category of data may be kept — published here, discharged by the module that holds it',
                )
            "
        >
            <RetentionRuleDialog
                :brands="props.brands"
                :can-manage-operator-wide="props.canManageOperatorWide"
                :clock-starts="props.clockStarts"
                :categories="props.categories"
            />
        </AdminPageHeader>

        <DataTableToolbar
            :show-search="false"
            :show-per-page="false"
            :filters="selectionDefs"
            :chips="chips"
            @update:filter="onFilterChange"
            @reset="onReset"
        />

        <p class="text-sm text-text-muted">
            {{
                $tChoice(
                    '{0} No concluded events currently counting for event-scoped rules.|{1} :count concluded event currently counting for event-scoped rules.|[2,*] :count concluded events currently counting for event-scoped rules.',
                    props.clocks,
                )
            }}
        </p>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <Card v-for="rule in props.rules" :key="rule.id">
                <CardHeader>
                    <CardTitle>{{ rule.dataCategory }}</CardTitle>
                </CardHeader>
                <CardContent class="flex flex-col gap-3">
                    <p class="text-sm">
                        {{
                            rule.clockStart === 'record_age'
                                ? $tChoice(
                                      '{1} :count month from each record|[2,*] :count months from each record',
                                      rule.retentionMonths,
                                  )
                                : $tChoice(
                                      '{1} :count month from the end of the event|[2,*] :count months from the end of the event',
                                      rule.retentionMonths,
                                  )
                        }}
                    </p>
                    <p
                        v-if="rule.currentCutoff"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Next sweep removes everything before :cutoff.',
                                { cutoff: rule.currentCutoff },
                            )
                        }}
                    </p>
                    <p class="text-xs text-text-muted">
                        {{ rule.brandName ?? $t('All brands') }}
                        <template v-if="rule.description">
                            · {{ rule.description }}
                        </template>
                    </p>
                    <label class="flex items-center gap-2 text-sm">
                        <Checkbox
                            :model-value="rule.active"
                            :disabled="
                                rule.brandId === null &&
                                !props.canManageOperatorWide
                            "
                            :aria-label="
                                $t('Rule :category active', {
                                    category: rule.dataCategory,
                                })
                            "
                            @update:model-value="() => toggleActive(rule)"
                        />
                        {{ $t('Active') }}
                    </label>
                </CardContent>
            </Card>
        </div>

        <p v-if="props.rules.length === 0" class="text-sm text-text-muted">
            {{ $t('No retention rules.') }}
        </p>
    </div>
</template>
