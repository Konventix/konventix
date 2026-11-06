<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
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
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    index as indexRules,
    store as storeRule,
    update as updateRule,
} from '@/routes/admin/retention';
import { retentionClockStartLabel } from '../../../lib/labels';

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
type RuleRow = {
    id: string;
    dataCategory: string;
    retentionMonths: number;
    clockStart: Konventix.Compliance.Enums.RetentionClockStart;
    description: string | null;
    active: boolean;
    brandName: string | null;
    brandId: string | null;
    currentCutoff: string | null;
};

const props = defineProps<{
    rules: RuleRow[];
    brands: { id: string; name: string }[];
    /** False for a brand user: operator-wide rules are read-only for them (#370). */
    canManageOperatorWide: boolean;
    filters: { brand: string | null };
    clockStarts: Konventix.Compliance.Enums.RetentionClockStart[];
    /** Only the categories a module discharges (#698), each with its clock. */
    categories: {
        value: string;
        clockStart: Konventix.Compliance.Enums.RetentionClockStart;
    }[];
    clocks: number;
}>();

const open = ref(false);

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

const form = useForm({
    brand_id: (props.canManageOperatorWide
        ? null
        : preselectBrandId(props.brands, selection.value?.brandId) || null) as
        string | null,
    data_category: '',
    retention_months: 12,
    clock_start: 'record_age',
    description: '',
    active: true,
});

// The clock follows the category: a module's listener acts on one kind of
// signal only, so the other clock would save a rule that deletes nothing.
function pickCategory(category: string): void {
    form.data_category = category;

    const clock = props.categories.find(
        (candidate) => candidate.value === category,
    )?.clockStart;

    if (clock) {
        form.clock_start = clock;
    }
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        brand_id: data.brand_id === '' ? null : data.brand_id,
        description: data.description === '' ? null : data.description,
    })).post(storeRule().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
}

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
            <Dialog v-model:open="open">
                <DialogTrigger as-child>
                    <Button>
                        <Plus class="size-4" />
                        {{ $t('New rule') }}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{{
                            $t('New retention rule')
                        }}</DialogTitle>
                    </DialogHeader>
                    <form class="flex flex-col gap-4" @submit.prevent="submit">
                        <div class="grid gap-2">
                            <Label for="rule-brand">{{ $t('Brand') }}</Label>
                            <NativeSelect
                                id="rule-brand"
                                v-model="form.brand_id"
                            >
                                <option
                                    v-if="props.canManageOperatorWide"
                                    :value="null"
                                >
                                    {{ $t('All brands (operator-wide)') }}
                                </option>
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
                            <Label for="rule-category">{{
                                $t('Data category')
                            }}</Label>
                            <NativeSelect
                                id="rule-category"
                                :model-value="form.data_category"
                                @update:model-value="
                                    (value) => pickCategory(String(value))
                                "
                            >
                                <option value="" disabled>
                                    {{ $t('Choose a category') }}
                                </option>
                                <option
                                    v-for="category in props.categories"
                                    :key="category.value"
                                    :value="category.value"
                                >
                                    {{ category.value }}
                                </option>
                            </NativeSelect>
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'Only categories a module deletes on its own are offered; a rule for any other category would delete nothing.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.data_category" />
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="rule-months">{{
                                    $t('Months')
                                }}</Label>
                                <Input
                                    id="rule-months"
                                    v-model="form.retention_months"
                                    type="number"
                                    min="1"
                                />
                                <InputError
                                    :message="form.errors.retention_months"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="rule-clock">{{
                                    $t('Clock starts')
                                }}</Label>
                                <NativeSelect
                                    id="rule-clock"
                                    v-model="form.clock_start"
                                    :disabled="form.data_category !== ''"
                                >
                                    <option
                                        v-for="clock in props.clockStarts"
                                        :key="clock"
                                        :value="clock"
                                    >
                                        {{ retentionClockStartLabel(clock) }}
                                    </option>
                                </NativeSelect>
                                <InputError
                                    :message="form.errors.clock_start"
                                />
                            </div>
                        </div>
                        <div class="grid gap-2">
                            <Label for="rule-description">{{
                                $t('Description')
                            }}</Label>
                            <Input
                                id="rule-description"
                                v-model="form.description"
                            />
                            <InputError :message="form.errors.description" />
                        </div>
                        <Button type="submit" :disabled="form.processing">
                            {{ $t('Create') }}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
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
