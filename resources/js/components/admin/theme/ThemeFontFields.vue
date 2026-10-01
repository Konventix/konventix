<script setup lang="ts">
/**
 * A font's metadata (D-THM-03): what the console calls it, the CSS family a
 * theme names, and the weights and styles the file covers. Shared by the
 * upload form and the edit dialog of the font list.
 */
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const props = defineProps<{
    idPrefix: string;
    errors: Partial<Record<string, string>>;
}>();

const displayName = defineModel<string>('displayName', { required: true });
const family = defineModel<string>('family', { required: true });
const weights = defineModel<number[]>('weights', { required: true });
const styles = defineModel<string[]>('styles', { required: true });

const weightOptions = [100, 200, 300, 400, 500, 600, 700, 800, 900];

const styleOptions = computed(() => [
    { value: 'normal', label: trans('Normal') },
    { value: 'italic', label: trans('Italic') },
]);

function withValue<T>(list: T[], value: T, on: boolean): T[] {
    const rest = list.filter((item) => item !== value);

    return on ? [...rest, value] : rest;
}

function errorFor(field: string): string | undefined {
    return (
        props.errors[field] ??
        Object.entries(props.errors).find(([key]) =>
            key.startsWith(`${field}.`),
        )?.[1]
    );
}
</script>

<template>
    <div class="grid gap-4">
        <div class="grid gap-1.5">
            <Label :for="`${idPrefix}-display-name`">{{
                $t('Display name')
            }}</Label>
            <Input
                :id="`${idPrefix}-display-name`"
                v-model="displayName"
                :aria-invalid="errorFor('displayName') ? 'true' : undefined"
            />
            <InputError :message="errorFor('displayName')" />
        </div>

        <div class="grid gap-1.5">
            <Label :for="`${idPrefix}-family`">{{ $t('Font family') }}</Label>
            <Input
                :id="`${idPrefix}-family`"
                v-model="family"
                :placeholder="'VT323'"
                :aria-invalid="errorFor('family') ? 'true' : undefined"
            />
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'The name themes use. Several files of one family — regular, bold, italic — share it.',
                    )
                }}
            </p>
            <InputError :message="errorFor('family')" />
        </div>

        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium">{{ $t('Weights') }}</legend>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Tick only what this file contains. A static file holds one weight; a variable font may hold a range.',
                    )
                }}
            </p>
            <div class="flex flex-wrap gap-3">
                <label
                    v-for="weight in weightOptions"
                    :key="weight"
                    class="flex items-center gap-1.5 text-sm"
                >
                    <Checkbox
                        :model-value="weights.includes(weight)"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (weights = withValue(
                                    weights,
                                    weight,
                                    value === true,
                                ))
                        "
                    />
                    {{ weight }}
                </label>
            </div>
            <InputError :message="errorFor('weights')" />
        </fieldset>

        <fieldset class="grid gap-2">
            <legend class="text-sm font-medium">{{ $t('Styles') }}</legend>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Tick italic only for an italic file; otherwise browsers stop slanting the text themselves.',
                    )
                }}
            </p>
            <div class="flex flex-wrap gap-3">
                <label
                    v-for="style in styleOptions"
                    :key="style.value"
                    class="flex items-center gap-1.5 text-sm"
                >
                    <Checkbox
                        :model-value="styles.includes(style.value)"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (styles = withValue(
                                    styles,
                                    style.value,
                                    value === true,
                                ))
                        "
                    />
                    {{ style.label }}
                </label>
            </div>
            <InputError :message="errorFor('styles')" />
        </fieldset>
    </div>
</template>
