<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as conditionsIndex,
    update as updateCondition,
} from '@/routes/admin/entry-conditions';
import EntryConditionFieldsCard from '../../../components/admin/EntryConditionFieldsCard.vue';
import EntryConditionUsageCard from '../../../components/admin/EntryConditionUsageCard.vue';
import EntryConditionVerificationCard from '../../../components/admin/EntryConditionVerificationCard.vue';
import EntryConditionCheckbox from '../../../components/EntryConditionCheckbox.vue';

/**
 * One entry condition (ADR-0066 §9.1): the sentence a registrant ticks, the
 * document the door will ask for, and how it is meant to be checked.
 *
 * Two things this screen says out loud, because neither is obvious from the
 * fields:
 *
 * - the **live preview** is the registrant's own checkbox, rendered by the
 *   very component the public form uses, with a character budget beside the
 *   text. A declaration nobody reads is not a declaration, and a
 *   three-paragraph one is a dark pattern rather than a longer sentence.
 * - `operator_checked` is **advisory** (D-REG-22). It fills the worklist on
 *   the registrations list and never gates a confirmation; the axis for "a
 *   human decides before this is confirmed" is `approval: required` on the
 *   type, and two mechanisms for one thing would be one too many.
 *
 * Nothing here is frozen and nothing here is retroactive: a rewording
 * changes what the next registrant is shown, never what a past one declared
 * (that is the snapshot on their own row).
 */
const props = defineProps<{
    condition: Konventix.Registration.Data.EntryConditionData & {
        id: string;
        brandName: string;
        assertions: number;
    };
    events: { id: string; name: string }[];
    options: Record<string, string[]>;
    types: Konventix.Registration.Data.RegistrationTypeOptionData[];
}>();

const form = useForm({
    eventId: props.condition.eventId,
    key: props.condition.key,
    name: props.condition.name,
    description: props.condition.description,
    assertionText: props.condition.assertionText,
    documentHint: props.condition.documentHint,
    verification: props.condition.verification,
});

useUnsavedChanges(() => form.isDirty);

/** The preview is the public component, fed the unsaved wording. */
const preview = computed(() => ({
    id: props.condition.id,
    key: form.key,
    name: form.name,
    assertionText: form.assertionText,
    documentHint: form.documentHint,
}));

function submit(): void {
    form.put(updateCondition(props.condition.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head
        :title="$t(':name — Entry condition', { name: props.condition.name })"
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.condition.name"
            :description="props.condition.brandName"
        >
            <span
                v-if="props.condition.archived"
                class="inline-flex rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning"
            >
                {{ $t('archived') }}
            </span>
            <Button variant="outline" as-child>
                <Link :href="conditionsIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All conditions') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <EntryConditionFieldsCard
                    v-model:key="form.key"
                    v-model:name="form.name"
                    v-model:event-id="form.eventId"
                    v-model:assertion-text="form.assertionText"
                    v-model:document-hint="form.documentHint"
                    v-model:description="form.description"
                    :events="props.events"
                    :errors="form.errors"
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Preview') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-3">
                        <p class="text-sm text-text-muted">
                            {{
                                $t(
                                    'Exactly what a registrant sees on the form.',
                                )
                            }}
                        </p>
                        <EntryConditionCheckbox
                            :condition="preview"
                            :model-value="false"
                            disabled
                        />
                    </CardContent>
                </Card>
            </div>

            <div class="flex flex-col gap-6">
                <EntryConditionVerificationCard
                    v-model:verification="form.verification"
                    :options="props.options"
                    :errors="form.errors"
                />

                <EntryConditionUsageCard
                    :condition="props.condition"
                    :types="props.types"
                />

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </div>
        </form>
    </div>
</template>
