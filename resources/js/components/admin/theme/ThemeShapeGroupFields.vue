<script setup lang="ts">
/**
 * One element group's shape (D-THM-02): corner radius, border width and
 * style, and a shadow — none, the platform's soft one, or a hard offset
 * shadow in one of the theme's colour tokens. Every edit emits a new object
 * so the page's form notices it (`form.isDirty`, ADR-0038). The inputs only
 * suggest the ranges; `ThemeDocumentValidator` refuses what leaves them.
 */
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ShapeGroupName } from '@/lib/themeShape';

type ShapeGroup = Konventix.Platform.Data.ThemeShapeGroupData;
type NumberField = 'radius' | 'borderWidth' | 'shadowX' | 'shadowY';
type ChoiceField = 'borderStyle' | 'shadow' | 'shadowColor';

const props = defineProps<{
    group: ShapeGroupName;
    legend: string;
    catalog: Konventix.Platform.Data.ThemeCatalogData;
    errors: Partial<Record<string, string>>;
}>();

const model = defineModel<ShapeGroup>({ required: true });

const colourNames = computed<string[]>(() =>
    props.catalog.groups.flatMap((group) =>
        group.tokens.map((token) => token.name),
    ),
);

const borderStyleLabels = computed<Record<string, string>>(() => ({
    solid: trans('Solid'),
    dashed: trans('Dashed'),
    double: trans('Double'),
    none: trans('No border'),
}));

const shadowLabels = computed<Record<string, string>>(() => ({
    none: trans('No shadow'),
    soft: trans('Soft'),
    hard: trans('Hard'),
}));

const selectClass =
    'h-9 rounded-md border border-input bg-surface px-3 text-sm text-text';

function fieldId(field: string): string {
    return `theme-shape-${props.group}-${field}`;
}

function errorFor(field: string): string | undefined {
    return props.errors[`shape.${props.group}.${field}`];
}

function setNumber(field: NumberField, raw: string | number | null): void {
    // A cleared field is a draft, not a 0: keep the previous value in the
    // model until the user types a number (the server validates the range).
    if (raw === null || raw === '') {
        return;
    }

    const value = Number(raw);

    if (!Number.isFinite(value)) {
        return;
    }

    model.value = { ...model.value, [field]: Math.trunc(value) };
}

function setChoice(field: ChoiceField, event: Event): void {
    const next: ShapeGroup = { ...model.value };

    next[field] = (event.target as HTMLSelectElement).value;
    model.value = next;
}
</script>

<template>
    <fieldset class="space-y-3 rounded-lg border border-border p-4">
        <legend class="px-1 text-sm font-medium">{{ legend }}</legend>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="grid gap-1.5">
                <Label :for="fieldId('radius')">{{
                    $t('Corner radius (px)')
                }}</Label>
                <Input
                    :id="fieldId('radius')"
                    type="number"
                    min="0"
                    :max="catalog.maxRadius"
                    :model-value="model.radius"
                    :aria-invalid="errorFor('radius') ? 'true' : undefined"
                    @update:model-value="
                        (value: string | number | null) =>
                            setNumber('radius', value)
                    "
                />
                <InputError :message="errorFor('radius')" />
            </div>

            <div class="grid gap-1.5">
                <Label :for="fieldId('borderWidth')">{{
                    $t('Border width (px)')
                }}</Label>
                <Input
                    :id="fieldId('borderWidth')"
                    type="number"
                    min="0"
                    :max="catalog.maxBorderWidth"
                    :model-value="model.borderWidth"
                    :aria-invalid="errorFor('borderWidth') ? 'true' : undefined"
                    @update:model-value="
                        (value: string | number | null) =>
                            setNumber('borderWidth', value)
                    "
                />
                <InputError :message="errorFor('borderWidth')" />
            </div>

            <div class="grid gap-1.5">
                <Label :for="fieldId('borderStyle')">{{
                    $t('Border style')
                }}</Label>
                <select
                    :id="fieldId('borderStyle')"
                    :class="selectClass"
                    :value="model.borderStyle"
                    :aria-invalid="errorFor('borderStyle') ? 'true' : undefined"
                    @change="setChoice('borderStyle', $event)"
                >
                    <option
                        v-for="style in catalog.borderStyles"
                        :key="style"
                        :value="style"
                    >
                        {{ borderStyleLabels[style] ?? style }}
                    </option>
                </select>
                <InputError :message="errorFor('borderStyle')" />
            </div>

            <div class="grid gap-1.5">
                <Label :for="fieldId('shadow')">{{ $t('Shadow') }}</Label>
                <select
                    :id="fieldId('shadow')"
                    :class="selectClass"
                    :value="model.shadow"
                    :aria-invalid="errorFor('shadow') ? 'true' : undefined"
                    @change="setChoice('shadow', $event)"
                >
                    <option
                        v-for="shadow in catalog.shadows"
                        :key="shadow"
                        :value="shadow"
                    >
                        {{ shadowLabels[shadow] ?? shadow }}
                    </option>
                </select>
                <InputError :message="errorFor('shadow')" />
            </div>
        </div>

        <div v-if="model.shadow === 'hard'" class="grid gap-3 sm:grid-cols-3">
            <div class="grid gap-1.5">
                <Label :for="fieldId('shadowX')">{{
                    $t('Shadow offset right (px)')
                }}</Label>
                <Input
                    :id="fieldId('shadowX')"
                    type="number"
                    :min="-catalog.maxShadowOffset"
                    :max="catalog.maxShadowOffset"
                    :model-value="model.shadowX"
                    :aria-invalid="errorFor('shadowX') ? 'true' : undefined"
                    @update:model-value="
                        (value: string | number | null) =>
                            setNumber('shadowX', value)
                    "
                />
                <InputError :message="errorFor('shadowX')" />
            </div>

            <div class="grid gap-1.5">
                <Label :for="fieldId('shadowY')">{{
                    $t('Shadow offset down (px)')
                }}</Label>
                <Input
                    :id="fieldId('shadowY')"
                    type="number"
                    :min="-catalog.maxShadowOffset"
                    :max="catalog.maxShadowOffset"
                    :model-value="model.shadowY"
                    :aria-invalid="errorFor('shadowY') ? 'true' : undefined"
                    @update:model-value="
                        (value: string | number | null) =>
                            setNumber('shadowY', value)
                    "
                />
                <InputError :message="errorFor('shadowY')" />
            </div>

            <div class="grid gap-1.5">
                <Label :for="fieldId('shadowColor')">{{
                    $t('Shadow colour')
                }}</Label>
                <select
                    :id="fieldId('shadowColor')"
                    :class="selectClass"
                    :value="model.shadowColor"
                    :aria-invalid="errorFor('shadowColor') ? 'true' : undefined"
                    @change="setChoice('shadowColor', $event)"
                >
                    <option
                        v-for="name in colourNames"
                        :key="name"
                        :value="name"
                    >
                        {{ name }}
                    </option>
                </select>
                <InputError :message="errorFor('shadowColor')" />
            </div>
        </div>
    </fieldset>
</template>
