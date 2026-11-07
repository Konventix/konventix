<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { update as updateModules } from '@/routes/admin/brands/modules';

/**
 * Per-brand module activation (ADR-0003). The page owns the form for its
 * unsaved-changes guard; kernel and core modules are listed read-only.
 */
const props = defineProps<{
    form: InertiaForm<{ modules: Record<string, boolean> }>;
    brandId: string;
    modules: Konventix.Platform.Data.BrandModuleData[];
    alwaysOn: string[];
}>();

const modulesForm = props.form;

function submit(): void {
    modulesForm.put(updateModules(props.brandId).url, {
        preserveScroll: true,
    });
}

function moduleLabel(module: string): string {
    return module
        .split('-')
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

/** The always-on modules as one list, for the "cannot be switched off" line. */
const alwaysOnModuleNames = computed(() =>
    props.alwaysOn.map(moduleLabel).join(', '),
);
</script>

<template>
    <Card id="modules" class="scroll-mt-20">
        <CardHeader>
            <CardTitle>{{ $t('Modules') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'What this brand offers. Switching a module off hides its routes, navigation and UI contributions for this brand only — the data stays.',
                        )
                    }}
                </p>

                <div class="flex flex-col gap-3">
                    <div
                        v-for="entry in props.modules"
                        :key="entry.module"
                        class="flex items-center gap-2"
                    >
                        <Checkbox
                            :id="`module-${entry.module}`"
                            :model-value="modulesForm.modules[entry.module]"
                            @update:model-value="
                                (value: boolean | 'indeterminate') => {
                                    modulesForm.modules[entry.module] =
                                        value === true;
                                }
                            "
                        />
                        <Label :for="`module-${entry.module}`">
                            {{ moduleLabel(entry.module) }}
                        </Label>
                    </div>
                </div>

                <div v-if="props.alwaysOn.length" class="flex flex-col gap-1">
                    <span class="text-xs font-medium text-text-muted">
                        {{ $t('Always on') }}
                    </span>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                ':modules — kernel and core modules cannot be switched off.',
                                { modules: alwaysOnModuleNames },
                            )
                        }}
                    </p>
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="modulesForm.processing"
                    >
                        {{ $t('Save modules') }}
                    </Button>
                    <span
                        v-if="modulesForm.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
