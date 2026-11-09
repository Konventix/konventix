<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import BadgeRulesController from '@/actions/Konventix/Admission/Http/Controllers/Admin/BadgeRulesController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import A6PdfUpload from '../../../components/badges/A6PdfUpload.vue';
import A6RuleEditor from '../../../components/badges/A6RuleEditor.vue';
import BadgeFieldRulesEditor from '../../../components/badges/BadgeFieldRulesEditor.vue';
import EntranceTabs from '../../../components/entrance/EntranceTabs.vue';

// local-type: one row of the "what applies" overview, built by BadgeRuleBook
type OverviewRow = {
    key: string;
    name: string | null;
    crew: boolean;
    enabled: boolean;
    source: string;
    a6: boolean;
    a6Routes: string[];
    a6Source: string;
};
// local-type: one row of the label field table
type FieldRule = { mode: string; default: boolean };

/**
 * The event's badge rule overrides (#759, D-BDG-16, D-BDG-20): the label for
 * the event, for crew and for each ticket type, and the label fields. Every
 * "Same as before" inherits from the level above (the brand's rules, set by
 * the operator). The overview shows what finally applies and where it comes
 * from.
 */
const props = defineProps<{
    tabs: Konventix.Admission.Data.EntranceTabsData;
    event: { id: string; name: string };
    rules: Konventix.Admission.Data.EventBadgeRulesData;
    typeNames: Record<string, string>;
    overview: OverviewRow[];
    brandConfigured: boolean;
    brandFields: Record<string, FieldRule>;
    fieldKeys: string[];
    document: { source: 'event' | 'brand' | null };
    withoutRules: 'today' | 'off';
}>();

const form = useForm({
    labelEnabled: props.rules.labelEnabled,
    crewLabel: props.rules.crewLabel,
    types: { ...props.rules.types } as Record<string, boolean | null>,
    a6: { ...props.rules.a6 },
    crewA6: { ...props.rules.crewA6 },
    typesA6: Object.fromEntries(
        Object.entries(props.rules.typesA6).map(([id, rule]) => [
            id,
            { ...rule },
        ]),
    ) as Record<string, Konventix.Admission.Data.A6RuleData>,
    overrideFields: props.rules.fields !== null,
    fields: (props.rules.fields ?? props.brandFields) as Record<
        string,
        FieldRule
    >,
});

useUnsavedChanges(() => form.isDirty);

const sources: Record<string, () => string> = {
    type: () => trans('Ticket type of this event'),
    event_crew: () => trans('Crew of this event'),
    event: () => trans('This event'),
    crew: () => trans('Crew of the brand'),
    brand: () => trans('Brand'),
    default: () => trans('Not set: as before'),
};

const routeNames: Record<string, () => string> = {
    download: () => trans('Download'),
    entrance: () => trans('Printer at the entrance'),
    batch: () => trans('Batch print in the console'),
};

function submit(): void {
    form.transform((data) => ({
        labelEnabled: data.labelEnabled,
        crewLabel: data.crewLabel,
        types: data.types,
        a6: data.a6,
        crewA6: data.crewA6,
        typesA6: data.typesA6,
        fields: data.overrideFields ? data.fields : null,
    })).put(BadgeRulesController.update(props.event.id).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="$t('Badges and labels')" />

    <EntranceTabs :tabs="tabs">
        <section class="flex flex-col gap-4" data-test="badge-rules-overview">
            <h2 class="text-lg font-semibold text-text">
                {{ $t('Badges and labels') }}
            </h2>
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Who gets a label at the first check-in. What is not set here follows the brand.',
                    )
                }}
            </p>
            <p
                v-if="!brandConfigured"
                class="text-sm text-text-muted"
                data-test="badge-rules-brand-unset"
            >
                <template v-if="withoutRules === 'off'">
                    {{
                        $t(
                            'The brand has no badge rules yet: nobody gets a label or an A6 badge until the operator saves them.',
                        )
                    }}
                </template>
                <template v-else>
                    {{
                        $t(
                            'The brand has no badge rules yet: every holder gets a label, as before.',
                        )
                    }}
                </template>
            </p>
            <ul class="flex flex-col gap-1 text-sm">
                <li
                    v-for="row in overview"
                    :key="row.key"
                    :data-test="`badge-overview-${row.key}`"
                >
                    <strong>{{ row.crew ? $t('Crew') : row.name }}</strong
                    >:
                    {{ row.enabled ? $t('Label') : $t('No label') }}
                    <span class="text-text-muted"
                        >({{ sources[row.source]() }})</span
                    >
                    ·
                    <template v-if="row.a6">
                        {{ $t('A6 badge') }}:
                        {{
                            row.a6Routes.length === 0
                                ? $t('no route')
                                : row.a6Routes
                                      .map((r) => routeNames[r]())
                                      .join(', ')
                        }}
                    </template>
                    <template v-else>{{ $t('No A6 badge') }}</template>
                    <span class="text-text-muted"
                        >({{ sources[row.a6Source]() }})</span
                    >
                </li>
            </ul>
        </section>

        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <div class="grid max-w-xs gap-2">
                <Label for="badge-event-label">{{ $t('This event') }}</Label>
                <NativeSelect
                    id="badge-event-label"
                    v-model="form.labelEnabled"
                    data-test="badge-event-label"
                >
                    <option :value="null">{{ $t('Same as the brand') }}</option>
                    <option :value="true">{{ $t('Label') }}</option>
                    <option :value="false">{{ $t('No label') }}</option>
                </NativeSelect>
                <InputError :message="form.errors.labelEnabled" />
            </div>

            <div class="grid max-w-md gap-2">
                <Label for="badge-event-a6-a6-enabled">{{
                    $t('A6 badge for this event')
                }}</Label>
                <A6RuleEditor
                    v-model="form.a6"
                    id-prefix="badge-event-a6"
                    :inherit-label="$t('Same as the brand')"
                />
            </div>

            <div class="grid max-w-md gap-2">
                <Label for="badge-event-crew-a6-a6-enabled">{{
                    $t('A6 badge for crew')
                }}</Label>
                <A6RuleEditor
                    v-model="form.crewA6"
                    id-prefix="badge-event-crew-a6"
                    :inherit-label="$t('Same as the event')"
                />
            </div>

            <div class="grid max-w-xs gap-2">
                <Label for="badge-event-crew">{{ $t('Crew') }}</Label>
                <NativeSelect
                    id="badge-event-crew"
                    v-model="form.crewLabel"
                    data-test="badge-event-crew"
                >
                    <option :value="null">{{ $t('Same as the event') }}</option>
                    <option :value="true">{{ $t('Label') }}</option>
                    <option :value="false">{{ $t('No label') }}</option>
                </NativeSelect>
            </div>

            <div
                v-for="(name, typeId) in typeNames"
                :key="typeId"
                class="grid max-w-xs gap-2"
            >
                <Label :for="`badge-type-${typeId}`">{{ name }}</Label>
                <NativeSelect
                    :id="`badge-type-${typeId}`"
                    v-model="form.types[typeId]"
                    :data-test="`badge-type-${typeId}`"
                >
                    <option :value="null">{{ $t('Same as the event') }}</option>
                    <option :value="true">{{ $t('Label') }}</option>
                    <option :value="false">{{ $t('No label') }}</option>
                </NativeSelect>
                <A6RuleEditor
                    v-model="form.typesA6[typeId]"
                    :id-prefix="`badge-type-${typeId}`"
                    :inherit-label="$t('Same as the event')"
                />
            </div>
            <p class="text-sm text-text-muted">
                {{ $t('Only ticket types that have been sold appear here.') }}
            </p>

            <label class="flex items-center gap-2 text-sm">
                <Checkbox
                    v-model="form.overrideFields"
                    data-test="badge-event-override-fields"
                />
                {{ $t('Set the label fields for this event') }}
            </label>
            <BadgeFieldRulesEditor
                v-if="form.overrideFields"
                v-model="form.fields"
                :id-prefix="`badge-event-${event.id}`"
                :keys="fieldKeys"
            />

            <div>
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save badge rules') }}
                </Button>
            </div>
        </form>

        <A6PdfUpload
            id-prefix="badge-event"
            :uploaded="rules.hasDocument"
            :inherited-from="document.source === 'brand' ? 'brand' : null"
            :upload-url="BadgeRulesController.pdf(event.id).url"
            :remove-url="BadgeRulesController.removePdf(event.id).url"
        />
    </EntranceTabs>
</template>
