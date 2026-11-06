<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref } from 'vue';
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
import { NativeSelect } from '@/components/ui/native-select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { preselectBrandId } from '@/lib/selectionFilters';
import { store as storeRule } from '@/routes/admin/retention';
import { retentionClockStartLabel } from '../../../lib/labels';

/** The "New rule" dialog of the retention list; it owns its form. */
const props = defineProps<{
    brands: { id: string; name: string }[];
    /** False for a brand user: operator-wide rules are read-only for them (#370). */
    canManageOperatorWide: boolean;
    clockStarts: Konventix.Compliance.Enums.RetentionClockStart[];
    /** Only the categories a module discharges (#698), each with its clock. */
    categories: Konventix.Compliance.Data.RetentionCategoryOptionData[];
}>();

const open = ref(false);

const selection = useConsoleSelection();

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
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button>
                <Plus class="size-4" />
                {{ $t('New rule') }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('New retention rule') }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="rule-brand">{{ $t('Brand') }}</Label>
                    <NativeSelect id="rule-brand" v-model="form.brand_id">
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
                    <Label for="rule-category">{{ $t('Data category') }}</Label>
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
                        <Label for="rule-months">{{ $t('Months') }}</Label>
                        <Input
                            id="rule-months"
                            v-model="form.retention_months"
                            type="number"
                            min="1"
                        />
                        <InputError :message="form.errors.retention_months" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="rule-clock">{{ $t('Clock starts') }}</Label>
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
                        <InputError :message="form.errors.clock_start" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="rule-description">{{
                        $t('Description')
                    }}</Label>
                    <Input id="rule-description" v-model="form.description" />
                    <InputError :message="form.errors.description" />
                </div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Create') }}
                </Button>
            </form>
        </DialogContent>
    </Dialog>
</template>
