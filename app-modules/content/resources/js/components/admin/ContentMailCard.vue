<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { formatDateTime, withZoneName } from '@/lib/datetime';
import { testMail } from '@/routes/admin/content';
/**
 * An announcement's mail wave (#354): the counts in the order an operator
 * reads them, the delivery log link and the test send.
 */
const props = defineProps<{
    entryId: string;
    mailWave: Konventix.Messaging.Data.MailWaveSummaryData;
    mailLogUrl: string | null;
    /** The test send's prefill: the operator's own address. */
    testMailAddresses: string[];
    /** The test sends the *saved* entry, so it waits while the form is dirty. */
    entryDirty: boolean;
}>();

/**
 * The wave's counts in the order an operator reads them: what went out,
 * what is still on its way, and what never will.
 */
const mailWaveCounts = computed<{ label: string; count: number }[]>(() => {
    const wave = props.mailWave;

    return [
        { label: trans('Sent'), count: wave.sent },
        { label: trans('Queued'), count: wave.queued },
        { label: trans('Held'), count: wave.held },
        { label: trans('Failed'), count: wave.failed },
        { label: trans('Suppressed'), count: wave.suppressed },
        { label: trans('Skipped'), count: wave.skipped },
        ...(wave.withheld > 0
            ? [{ label: trans('Withheld'), count: wave.withheld }]
            : []),
    ];
});

/**
 * The test send is a one-shot action, not an edit form, so it carries no
 * unsaved-changes guard (ADR-0038 covers edit forms). It sends the *saved*
 * entry, which is why it waits while the entry form is dirty.
 */
const testMailForm = useForm({
    addresses: props.testMailAddresses.join('\n'),
});

/** `addresses` and every `addresses.N` the server refused, keyed by field. */
const testMailErrors = computed<{ field: string; message: string }[]>(() =>
    Object.entries(testMailForm.errors as Record<string, string | undefined>)
        .filter(
            ([field, message]) =>
                (field === 'addresses' || field.startsWith('addresses.')) &&
                message !== undefined,
        )
        .map(([field, message]) => ({ field, message: message as string })),
);

function sendTestMail(): void {
    testMailForm
        .transform((data) => ({
            addresses: data.addresses
                .split('\n')
                .map((line) => line.trim())
                .filter(Boolean),
        }))
        .post(testMail(props.entryId).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Mail') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <dl class="grid grid-cols-3 gap-2">
                <div
                    v-for="tile in mailWaveCounts"
                    :key="tile.label"
                    class="rounded-md border border-border px-2 py-1.5"
                >
                    <dt class="text-xs text-text-muted">
                        {{ tile.label }}
                    </dt>
                    <dd class="text-lg font-semibold tabular-nums">
                        {{ tile.count }}
                    </dd>
                </div>
            </dl>

            <p v-if="mailWave.expectedDoneAt" class="text-sm text-text-muted">
                {{
                    $t('About done at :time', {
                        time: formatDateTime(
                            mailWave.expectedDoneAt,
                            withZoneName,
                        ),
                    })
                }}
            </p>

            <Button v-if="mailLogUrl" variant="outline" as-child>
                <Link :href="mailLogUrl">
                    {{ $t('Open in message log') }}
                </Link>
            </Button>

            <form class="grid gap-2" @submit.prevent="sendTestMail">
                <Label for="entry-test-mail">{{
                    $t('Test recipients (one address per line, up to 10)')
                }}</Label>
                <textarea
                    id="entry-test-mail"
                    v-model="testMailForm.addresses"
                    rows="3"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <InputError
                    v-for="error in testMailErrors"
                    :key="error.field"
                    :message="error.message"
                />
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="entryDirty || testMailForm.processing"
                >
                    {{ $t('Send test') }}
                </Button>
                <p v-if="entryDirty" class="text-xs text-text-muted">
                    {{ $t('Save first — the test uses the saved text.') }}
                </p>
            </form>
        </CardContent>
    </Card>
</template>
