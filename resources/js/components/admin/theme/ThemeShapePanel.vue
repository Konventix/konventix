<script setup lang="ts">
/**
 * The Shape tab (D-THM-02): controls, surfaces and overlays, each with its
 * own radius, border and shadow.
 */
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import ThemeShapeGroupFields from '@/components/admin/theme/ThemeShapeGroupFields.vue';
import type { ShapeGroupName } from '@/lib/themeShape';

defineProps<{
    catalog: Konventix.Platform.Data.ThemeCatalogData;
    errors: Partial<Record<string, string>>;
}>();

const shape = defineModel<Konventix.Platform.Data.ThemeShapeData>({
    required: true,
});

const groups = computed<{ key: ShapeGroupName; legend: string }[]>(() => [
    { key: 'controls', legend: trans('Controls — buttons, inputs, badges') },
    { key: 'surfaces', legend: trans('Surfaces — cards, panels') },
    { key: 'overlays', legend: trans('Overlays — dialogs, menus, tooltips') },
]);

function setGroup(
    key: ShapeGroupName,
    value: Konventix.Platform.Data.ThemeShapeGroupData,
): void {
    const next: Konventix.Platform.Data.ThemeShapeData = { ...shape.value };

    next[key] = value;
    shape.value = next;
}
</script>

<template>
    <div class="space-y-4">
        <ThemeShapeGroupFields
            v-for="group in groups"
            :key="group.key"
            :group="group.key"
            :legend="group.legend"
            :catalog="catalog"
            :errors="errors"
            :model-value="shape[group.key]"
            @update:model-value="
                (value: Konventix.Platform.Data.ThemeShapeGroupData) =>
                    setGroup(group.key, value)
            "
        />
    </div>
</template>
