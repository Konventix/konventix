<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    test as sendTestMail,
    update as updateMailSettings,
} from '@/routes/admin/mail-settings';
import BrandBounceSection from '../../../components/mail-settings/BrandBounceSection.vue';
import MailPreviewCard from '../../../components/mail-settings/MailPreviewCard.vue';
import MailSenderIdentityCard from '../../../components/mail-settings/MailSenderIdentityCard.vue';
import MailTransportCard from '../../../components/mail-settings/MailTransportCard.vue';
import RecentBouncesCard from '../../../components/mail-settings/RecentBouncesCard.vue';
import SendingQuotaCard from '../../../components/mail-settings/SendingQuotaCard.vue';
import {
    bounceFormDefaults,
    bouncePayload,
} from '../../../lib/useBounceMailboxForm';
import type { BounceSettingsProps } from '../../../lib/useBounceMailboxForm';

/**
 * One brand's sender identity, quiet-hours timezone (ADR-0041), sending
 * quota (Task 14) and transport (ADR-0028). The stored SMTP password never
 * travels back here: an empty password field on an already-configured
 * transport keeps the stored secret. A blank quota field keeps the
 * configured default, which the placeholder shows.
 */
type Props = BounceSettingsProps & {
    brand: { id: string; name: string };
    identity: Konventix.Messaging.Data.BrandMailIdentityData;
    quotaDefaults: { perHour: number; perDay: number };
    settings: {
        fromName: string;
        fromAddress: string;
        replyTo: string | null;
        timezone: string | null;
        useCustomTransport: boolean;
        smtpHost: string | null;
        smtpPort: number | null;
        smtpUsername: string | null;
        smtpScheme: string | null;
        hasSmtpPassword: boolean;
        mailQuotaPerHour: number | null;
        mailQuotaPerDay: number | null;
    };
};

const props = defineProps<Props>();

function sendTest(): void {
    router.post(sendTestMail(props.brand.id).url, {}, { preserveScroll: true });
}

const form = useForm({
    fromName: props.settings.fromName,
    fromAddress: props.settings.fromAddress,
    replyTo: props.settings.replyTo,
    timezone: props.settings.timezone,
    useCustomTransport: props.settings.useCustomTransport,
    smtpHost: props.settings.smtpHost,
    smtpPort: props.settings.smtpPort,
    smtpUsername: props.settings.smtpUsername,
    smtpPassword: null as string | null,
    smtpScheme: props.settings.smtpScheme,
    mailQuotaPerHour: props.settings.mailQuotaPerHour,
    mailQuotaPerDay: props.settings.mailQuotaPerDay,
    ...bounceFormDefaults(props.settings),
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({
        ...data,
        smtpPassword: data.smtpPassword === '' ? null : data.smtpPassword,
        // A cleared number input reads as '' — that is "back to the default".
        mailQuotaPerHour: blankToNull(data.mailQuotaPerHour),
        mailQuotaPerDay: blankToNull(data.mailQuotaPerDay),
        bounce: bouncePayload(data),
    })).put(updateMailSettings(props.brand.id).url, { preserveScroll: true });
}

function blankToNull(value: number | string | null): number | null {
    return value === '' || value === null ? null : Number(value);
}
</script>

<template>
    <Head :title="$t('Mail settings — :brand', { brand: brand.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Mail settings — :brand', { brand: brand.name })"
            :description="
                $t(
                    'Sender identity, transport, sending quota and quiet-hours timezone for this brand',
                )
            "
        />

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <MailSenderIdentityCard :form="form" />

                <MailTransportCard
                    :form="form"
                    :has-smtp-password="settings.hasSmtpPassword"
                />

                <BrandBounceSection
                    v-model="form.bounce"
                    v-model:enabled="form.useBounceMailbox"
                    :brand-id="brand.id"
                    :custom-transport="form.useCustomTransport"
                    :from-address="form.fromAddress"
                    :errors="form.errors"
                    :settings="settings"
                    :operator-mailbox-configured="operatorMailboxConfigured"
                    :allow-unencrypted="allowUnencrypted"
                />

                <SendingQuotaCard
                    v-model:per-hour="form.mailQuotaPerHour"
                    v-model:per-day="form.mailQuotaPerDay"
                    :defaults="quotaDefaults"
                    :errors="form.errors"
                />
            </div>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save mail settings') }}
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

        <RecentBouncesCard
            v-if="recentBounces !== null"
            :bounces="recentBounces"
            :can-open-suppression-list="canOpenSuppressionList"
        />

        <MailPreviewCard :identity="identity" @test="sendTest" />
    </div>
</template>
