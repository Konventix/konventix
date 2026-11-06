<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { update as updateFeatures } from '@/routes/admin/brands/features';

/**
 * Per-brand features with no module behind them (ADR-0047). The page owns the
 * form for its unsaved-changes guard.
 */
const props = defineProps<{
    form: InertiaForm<{ features: Record<string, boolean> }>;
    brandId: string;
    features: Konventix.Platform.Data.BrandFeatureData[];
}>();

const featuresForm = props.form;

function submit(): void {
    featuresForm.put(updateFeatures(props.brandId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Features') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Per-brand features with no module behind them — switching one off hides its routes, navigation and UI contributions for this brand only, the data stays.',
                        )
                    }}
                </p>

                <div class="flex flex-col gap-3">
                    <div
                        v-for="entry in props.features"
                        :key="entry.name"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`feature-${entry.name}`"
                            :model-value="featuresForm.features[entry.name]"
                            @update:model-value="
                                (value: boolean | 'indeterminate') => {
                                    featuresForm.features[entry.name] =
                                        value === true;
                                }
                            "
                        />
                        <div class="flex flex-col gap-0.5">
                            <Label :for="`feature-${entry.name}`">
                                {{ entry.label }}
                            </Label>
                            <p class="text-xs text-text-muted">
                                {{ entry.description }}
                            </p>
                        </div>
                    </div>
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="featuresForm.processing"
                    >
                        {{ $t('Save features') }}
                    </Button>
                    <span
                        v-if="featuresForm.isDirty"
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
