<script setup lang="ts">
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

type Rule = Konventix.Admission.Data.A6RuleData;

/**
 * One level's answer about the A6 badge (#759, D-BDG-15, D-BDG-16): handed
 * out or not, and by which routes. "Same as above" inherits; the console's
 * single print needs no route (D-BDG-26).
 */
const props = defineProps<{
    idPrefix: string;
    modelValue: Rule;
    /** The option that inherits, worded for the level, or null for the brand, which has none. */
    inheritLabel: string | null;
}>();

const emit = defineEmits<{
    (e: 'update:modelValue', value: Rule): void;
}>();

function change(patch: Partial<Rule>): void {
    emit('update:modelValue', { ...props.modelValue, ...patch });
}

function toggle(route: string, on: boolean): void {
    const current = props.modelValue.routes ?? [];

    change({
        routes: on
            ? [...current.filter((r) => r !== route), route]
            : current.filter((r) => r !== route),
    });
}

function choose(value: string): void {
    change({
        enabled: value === '' ? null : value === 'yes',
        routes: value === 'yes' ? (props.modelValue.routes ?? []) : null,
    });
}
</script>

<template>
    <div class="grid gap-2" :data-test="`${idPrefix}-a6`">
        <NativeSelect
            :id="`${idPrefix}-a6-enabled`"
            :model-value="
                modelValue.enabled === null
                    ? ''
                    : modelValue.enabled
                      ? 'yes'
                      : 'no'
            "
            :data-test="`${idPrefix}-a6-enabled`"
            @update:model-value="choose(String($event))"
        >
            <option v-if="inheritLabel !== null" value="">
                {{ inheritLabel }}
            </option>
            <option v-else value="">{{ $t('No A6 badge') }}</option>
            <option value="yes">{{ $t('A6 badge') }}</option>
            <option value="no">{{ $t('No A6 badge') }}</option>
        </NativeSelect>
        <div
            v-if="modelValue.enabled === true"
            class="flex flex-wrap items-center gap-4 text-sm"
        >
            <label class="flex items-center gap-2">
                <Checkbox
                    :model-value="modelValue.routes?.includes('download')"
                    :data-test="`${idPrefix}-a6-download`"
                    @update:model-value="toggle('download', $event === true)"
                />
                {{ $t('Download') }}
            </label>
            <label class="flex items-center gap-2">
                <Checkbox
                    :model-value="modelValue.routes?.includes('entrance')"
                    :data-test="`${idPrefix}-a6-entrance`"
                    @update:model-value="toggle('entrance', $event === true)"
                />
                {{ $t('Printer at the entrance') }}
            </label>
            <label class="flex items-center gap-2">
                <Checkbox
                    :model-value="modelValue.routes?.includes('batch')"
                    :data-test="`${idPrefix}-a6-batch`"
                    @update:model-value="toggle('batch', $event === true)"
                />
                {{ $t('Batch print in the console') }}
            </label>
        </div>
        <Label v-else class="sr-only" :for="`${idPrefix}-a6-enabled`">
            {{ $t('A6 badge') }}
        </Label>
    </div>
</template>
