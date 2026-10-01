<script setup lang="ts">
/**
 * The Fonts tab (D-THM-03): a heading and a body font from the operator's
 * font list, or the platform font. A theme names families, not files — a
 * family may consist of several files.
 */
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

const props = defineProps<{
    fontLibrary: Konventix.Platform.Data.ThemeFontData[];
    errors: Partial<Record<string, string>>;
}>();

const fonts = defineModel<Konventix.Platform.Data.ThemeFontsData>({
    required: true,
});

const families = computed<string[]>(() =>
    [...new Set(props.fontLibrary.map((font) => font.family))].sort(),
);

const slots = computed(() => [
    { key: 'heading' as const, label: trans('Heading font') },
    { key: 'body' as const, label: trans('Body font') },
]);

function setFamily(slot: 'heading' | 'body', event: Event): void {
    const value = (event.target as HTMLSelectElement).value;
    const next: Konventix.Platform.Data.ThemeFontsData = { ...fonts.value };

    next[slot] = value === '' ? null : value;
    fonts.value = next;
}
</script>

<template>
    <div class="space-y-4">
        <p v-if="families.length === 0" class="text-sm text-text-muted">
            {{
                $t(
                    'The font list is empty. Fonts are uploaded under Fonts in the console.',
                )
            }}
        </p>

        <div v-for="slot in slots" :key="slot.key" class="grid gap-1.5">
            <Label :for="`theme-font-${slot.key}`">{{ slot.label }}</Label>
            <select
                :id="`theme-font-${slot.key}`"
                class="h-9 rounded-md border border-input bg-surface px-3 text-sm text-text"
                :value="fonts[slot.key] ?? ''"
                :aria-invalid="errors[`fonts.${slot.key}`] ? 'true' : undefined"
                @change="setFamily(slot.key, $event)"
            >
                <option value="">{{ $t('Platform font') }}</option>
                <option
                    v-for="family in families"
                    :key="family"
                    :value="family"
                >
                    {{ family }}
                </option>
            </select>
            <InputError :message="errors[`fonts.${slot.key}`]" />
        </div>

        <p class="text-xs text-text-muted">
            {{
                $t(
                    'A font that cannot be loaded falls back to the platform font.',
                )
            }}
        </p>
    </div>
</template>
