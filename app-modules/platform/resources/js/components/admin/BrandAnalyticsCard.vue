<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/brands/analytics';

/**
 * The brand's Plausible site (#90, D-ANA-01) — a card on the brand edit page,
 * contributed through `BrandSettingsCard` and shown only where the
 * installation has a Plausible instance and the viewer may save it. The id is
 * the file name of the tracker the Plausible dashboard issues for the
 * brand's site; empty switches analytics off for the brand. Its own form and
 * its own ADR-0038 dirty guard.
 */
const props = defineProps<{
    brandId: string;
    scriptId: string | null;
    instanceUrl: string;
    /** Whether this installation sends anything right now (production, or switched on). */
    instanceOn: boolean;
}>();

const form = useForm({ scriptId: props.scriptId ?? '' });

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({
        scriptId: data.scriptId.trim() === '' ? null : data.scriptId.trim(),
    })).put(update(props.brandId).url, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle class="flex items-center gap-2">
                {{ $t('Visitor statistics (Plausible)') }}
                <Badge v-if="!instanceOn" variant="secondary">
                    {{ $t('Off on this installation') }}
                </Badge>
            </CardTitle>
        </CardHeader>
        <CardContent>
            <form
                class="flex flex-col gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Counts visits and the ticket funnel on this brand’s public site, without cookies and without personal data. The console is never counted. Create one site per brand domain at :url, then paste the id of its tracker here.',
                            { url: instanceUrl },
                        )
                    }}
                </p>
                <div class="grid gap-2">
                    <Label for="brand-analytics-script-id">
                        {{ $t('Tracker id') }}
                    </Label>
                    <Input
                        id="brand-analytics-script-id"
                        v-model="form.scriptId"
                        :placeholder="'pa-…'"
                        autocomplete="off"
                        spellcheck="false"
                        aria-describedby="brand-analytics-script-id-hint"
                    />
                    <p
                        id="brand-analytics-script-id-hint"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'The file name of the tracker, such as pa-AbCdEf123. Leave empty to switch statistics off for this brand.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.scriptId" />
                </div>
                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save statistics settings') }}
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
        </CardContent>
    </Card>
</template>
