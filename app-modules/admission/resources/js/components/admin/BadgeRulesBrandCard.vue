<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import BrandBadgeRulesController from '@/actions/Konventix/Admission/Http/Controllers/Admin/BrandBadgeRulesController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/brands/badge-rules';
import A6PdfUpload from '../badges/A6PdfUpload.vue';
import A6RuleEditor from '../badges/A6RuleEditor.vue';
import BadgeFieldRulesEditor from '../badges/BadgeFieldRulesEditor.vue';

/**
 * The brand's badge rules (#759, D-BDG-16, D-BDG-18, D-BDG-20), a card on the
 * brand edit page for the operator only. Until it is saved nothing changes:
 * every ticket holder gets a label at the first check-in, as before the rules
 * existed (unless the deployment switched that default off). Saving makes
 * these rules decide; events and ticket types can
 * override them (Einlass, Badges and labels).
 */
const props = defineProps<{
    brandId: string;
    rules: Konventix.Admission.Data.BrandBadgeRulesData;
}>();

const form = useForm({
    labelEnabled: props.rules.labelEnabled,
    crewLabel: props.rules.crewLabel,
    fields: props.rules.fields,
    a6: { ...props.rules.a6 },
    crewA6: { ...props.rules.crewA6 },
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(update(props.brandId).url, { preserveScroll: true });
}
</script>

<template>
    <Card data-test="badge-rules-card">
        <CardHeader>
            <CardTitle>{{ $t('Badges and labels') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <p
                    v-if="!rules.configured"
                    class="text-sm text-text-muted"
                    data-test="badge-rules-unset"
                >
                    {{
                        $t(
                            'Not set yet: every ticket holder gets a label at the first check-in, as before. Saving makes these rules decide.',
                        )
                    }}
                </p>

                <label class="flex items-center gap-2 text-sm">
                    <Checkbox
                        v-model="form.labelEnabled"
                        data-test="badge-rules-label"
                    />
                    {{ $t('Print a label at the first check-in') }}
                </label>
                <InputError :message="form.errors.labelEnabled" />

                <div class="grid max-w-xs gap-2">
                    <Label :for="`badge-crew-${brandId}`">{{
                        $t('Crew')
                    }}</Label>
                    <NativeSelect
                        :id="`badge-crew-${brandId}`"
                        v-model="form.crewLabel"
                        data-test="badge-rules-crew"
                    >
                        <option :value="null">
                            {{ $t('Same as the brand') }}
                        </option>
                        <option :value="true">{{ $t('Label') }}</option>
                        <option :value="false">{{ $t('No label') }}</option>
                    </NativeSelect>
                </div>

                <div class="grid max-w-md gap-2">
                    <Label :for="`badge-brand-${brandId}-a6-enabled`">{{
                        $t('A6 badge')
                    }}</Label>
                    <A6RuleEditor
                        v-model="form.a6"
                        :id-prefix="`badge-brand-${brandId}`"
                        :inherit-label="null"
                    />
                </div>
                <div class="grid max-w-md gap-2">
                    <Label :for="`badge-brand-crew-${brandId}-a6-enabled`">{{
                        $t('A6 badge for crew')
                    }}</Label>
                    <A6RuleEditor
                        v-model="form.crewA6"
                        :id-prefix="`badge-brand-crew-${brandId}`"
                        :inherit-label="$t('Same as the brand')"
                    />
                </div>

                <BadgeFieldRulesEditor
                    v-model="form.fields"
                    :id-prefix="`badge-brand-${brandId}`"
                    :keys="[
                        'username',
                        'name',
                        'seat',
                        'ticket_type',
                        'social_handles',
                        'qr',
                    ]"
                />

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save badge rules') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
            <div class="mt-6">
                <A6PdfUpload
                    :id-prefix="`badge-brand-${brandId}`"
                    :uploaded="rules.hasDocument"
                    :upload-url="BrandBadgeRulesController.pdf(brandId).url"
                    :remove-url="
                        BrandBadgeRulesController.removePdf(brandId).url
                    "
                />
            </div>
        </CardContent>
    </Card>
</template>
