<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { formatDateTime, withDateTimeSettings } from '@/lib/datetime';
import { update } from '@/routes/admin/settings/operator';
import OperatorAccountsCard from '../../../components/admin/operator/OperatorAccountsCard.vue';
import OperatorAddressCard from '../../../components/admin/operator/OperatorAddressCard.vue';
import OperatorIdentityCard from '../../../components/admin/operator/OperatorIdentityCard.vue';
import OperatorTaxCard from '../../../components/admin/operator/OperatorTaxCard.vue';

/**
 * The operator running this instance (ADR-0001), and the legal identity every
 * invoice is issued under (ADR-0030).
 *
 * There is no operator picker and no id in the URL: the admin host resolves
 * exactly one operator, and that is the one this page edits.
 *
 * The host itself is not editable here. Changing the address the console
 * answers on, from a page served on that address, is how somebody locks
 * themselves out — it belongs with provisioning.
 */
const props = defineProps<{
    operator: Konventix.Platform.Data.OperatorSettingsData;
    /**
     * The environment has closed signups for the whole instance
     * (`SIGNUPS_ENABLED=false`). The switch below still saves, but cannot
     * re-open them — so the page says so beside it.
     */
    signupsForcedClosed: boolean;
    /** The operator's MCP host (D-MCP-06), set at install; null means no MCP. */
    mcpHost: string | null;
}>();

// Nullable columns arrive as null and bind to text inputs as empty strings —
// an <input> has no concept of null. `UpdateOperatorSettings` turns them back
// into nulls on the way in, so a cleared field ends up null in the database
// rather than an empty string that reads as "set to nothing".
const form = useForm({
    name: props.operator.name,
    legalName: props.operator.legalName,
    contactEmail: props.operator.contactEmail ?? '',
    addressLine: props.operator.addressLine ?? '',
    postalCode: props.operator.postalCode ?? '',
    city: props.operator.city ?? '',
    countryCode: props.operator.countryCode,
    vatId: props.operator.vatId ?? '',
    taxNumber: props.operator.taxNumber ?? '',
    smallBusinessScheme: props.operator.smallBusinessScheme,
    signupsOpen: props.operator.signupsOpen,
    apiEnabled: props.operator.apiEnabled,
    mcpEnabled: props.operator.mcpEnabled ?? false,
    dateFormat: props.operator.dateFormat,
    timeFormat: props.operator.timeFormat,
    locale: props.operator.locale,
});

/** The locales this instance ships, each named in its own language. */
const page = usePage();

/**
 * A sample rendered with whatever is currently picked (#242), so the choice
 * is read as a date rather than as a pattern. It is the same helper every
 * page and every table uses, driven off the form rather than off the saved
 * setting — the preview moves before the save does.
 */
const sample = computed(() =>
    withDateTimeSettings(
        { dateFormat: form.dateFormat, timeFormat: form.timeFormat },
        () => formatDateTime('2026-09-08T14:05:00+00:00'),
    ),
);

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(update().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Operator settings')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Operator settings')"
            :description="
                $t(
                    'The legal entity running this instance. Its identity appears on every invoice.',
                )
            "
        />

        <form class="grid max-w-3xl gap-6" @submit.prevent="submit">
            <OperatorIdentityCard :form="form" />

            <OperatorAddressCard :form="form" />

            <OperatorTaxCard :form="form" />

            <OperatorAccountsCard
                :form="form"
                :mcp-host="mcpHost"
                :signups-forced-closed="signupsForcedClosed"
            />

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Language') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid gap-2">
                    <Label for="locale">{{ $t('Default language') }}</Label>
                    <NativeSelect
                        id="locale"
                        v-model="form.locale"
                        required
                        aria-describedby="locale-hint"
                        class="max-w-xs"
                    >
                        <option
                            v-for="option in page.props.locales"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.name }}
                        </option>
                    </NativeSelect>
                    <p id="locale-hint" class="text-xs text-text-muted">
                        {{
                            $t(
                                'What every brand speaks unless it picks its own language, and what a person reads unless they pick theirs.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.locale" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{{ $t('Dates and times') }}</CardTitle>
                </CardHeader>
                <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <p class="text-xs text-text-muted sm:col-span-2">
                        {{
                            $t(
                                'How this instance writes a date and a time — on every console page, in every mail and on every invoice. Each person still reads them in their own timezone, which they set on their profile. With Automatic the digits follow the language of whoever reads them; month names always do.',
                            )
                        }}
                    </p>

                    <div class="grid gap-2">
                        <Label for="dateFormat">{{ $t('Date format') }}</Label>
                        <NativeSelect id="dateFormat" v-model="form.dateFormat">
                            <option value="DD.MM.YYYY">
                                {{ $t('DD.MM.YYYY') }}
                            </option>
                            <option value="MM/DD/YYYY">
                                {{ $t('MM/DD/YYYY') }}
                            </option>
                            <option value="YYYY-MM-DD">
                                {{ $t('YYYY-MM-DD') }}
                            </option>
                            <option value="automatic">
                                {{ $t('Automatic (follows the language)') }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.dateFormat" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="timeFormat">{{ $t('Time format') }}</Label>
                        <NativeSelect id="timeFormat" v-model="form.timeFormat">
                            <option value="24h">
                                {{ $t('24-hour (14:05)') }}
                            </option>
                            <option value="12h">
                                {{ $t('12-hour (2:05 PM)') }}
                            </option>
                            <option value="automatic">
                                {{ $t('Automatic (follows the language)') }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.timeFormat" />
                    </div>

                    <!--
                        A live region, because the only thing that changes when
                        either select moves is the sample: without it a screen
                        reader hears the option it picked and never the result
                        (ADR-0055). The element is always rendered and only its
                        text changes, which is what a live region announces.
                    -->
                    <p
                        class="text-sm text-text-muted sm:col-span-2"
                        role="status"
                        data-test="date-format-sample"
                    >
                        {{ $t('A timestamp reads as') }}
                        <span class="font-medium text-text">{{ sample }}</span>
                        .
                    </p>
                </CardContent>
            </Card>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ form.processing ? $t('Saving…') : $t('Save changes') }}
                </Button>
                <!--
                    The region is always in the document and only its text
                    appears: a `role="status"` inserted in the same tick as its
                    own content is announced by essentially no screen reader,
                    because there was no live region to observe when the text
                    arrived (ADR-0055).
                -->
                <span role="status" class="text-sm text-warning">
                    <template v-if="form.isDirty">{{
                        $t('Unsaved changes')
                    }}</template>
                </span>
            </div>
        </form>
    </div>
</template>
