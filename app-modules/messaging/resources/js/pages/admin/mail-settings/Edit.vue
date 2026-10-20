<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    bounceTest,
    test as sendTestMail,
    update as updateMailSettings,
} from '@/routes/admin/mail-settings';
import BounceMailboxCard from '../../../components/mail-settings/BounceMailboxCard.vue';
import MailPreviewCard from '../../../components/mail-settings/MailPreviewCard.vue';
import RecentBouncesCard from '../../../components/mail-settings/RecentBouncesCard.vue';
import { bounceErrors } from '../../../lib/bounceMailbox';
import type { BounceMailboxFields } from '../../../lib/bounceMailbox';
import {
    bounceFormDefaults,
    bouncePayload,
} from '../../../lib/useBounceMailboxForm';

/**
 * One brand's sender identity, quiet-hours timezone (ADR-0041), sending
 * quota (Task 14) and transport (ADR-0028). The stored SMTP password never
 * travels back here: an empty password field on an already-configured
 * transport keeps the stored secret. A blank quota field keeps the
 * configured default, which the placeholder shows.
 */
type Props = {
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
        useBounceMailbox: boolean;
        bounce: BounceMailboxFields;
        hasBounceImapPassword: boolean;
    };
    operatorMailboxConfigured: boolean;
    recentBounces: Konventix.Messaging.Data.MailBounceRowData[] | null;
    canOpenSuppressionList: boolean;
    allowUnencrypted: boolean;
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
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Sender identity') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="grid gap-2">
                            <Label for="from-name">{{ $t('From name') }}</Label>
                            <Input id="from-name" v-model="form.fromName" />
                            <InputError :message="form.errors.fromName" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="from-address">{{
                                $t('From address')
                            }}</Label>
                            <Input
                                id="from-address"
                                v-model="form.fromAddress"
                                type="email"
                                :placeholder="'hello@brand.example'"
                            />
                            <InputError :message="form.errors.fromAddress" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="reply-to">{{
                                $t('Support address (optional)')
                            }}</Label>
                            <Input
                                id="reply-to"
                                v-model="form.replyTo"
                                type="email"
                            />
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        "Replies to this brand's mail go here, and the shop footer shows it. Empty: the operator's contact address is used instead, and shown publicly.",
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.replyTo" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="timezone">{{
                                $t('Quiet-hours timezone')
                            }}</Label>
                            <Input
                                id="timezone"
                                v-model="form.timezone"
                                :placeholder="'Europe/Berlin'"
                            />
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'Fallback for recipients without their own timezone: digests defer to 08:00 in this zone.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.timezone" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Transport') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="flex items-center gap-2">
                            <Checkbox
                                id="custom-transport"
                                :model-value="form.useCustomTransport"
                                @update:model-value="
                                    (value: boolean | 'indeterminate') => {
                                        form.useCustomTransport =
                                            value === true;
                                    }
                                "
                            />
                            <Label for="custom-transport">
                                {{
                                    $t(
                                        'Send through this brand’s own SMTP server',
                                    )
                                }}
                            </Label>
                        </div>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'Unchecked, the brand sends through the application’s default mailer. Deliverability and reputation are per sending domain — a brand with its own domain should bring its own transport.',
                                )
                            }}
                        </p>

                        <template v-if="form.useCustomTransport">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <Label for="smtp-host">{{
                                        $t('Host')
                                    }}</Label>
                                    <Input
                                        id="smtp-host"
                                        v-model="form.smtpHost"
                                    />
                                    <InputError
                                        :message="form.errors.smtpHost"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label for="smtp-port">{{
                                        $t('Port')
                                    }}</Label>
                                    <Input
                                        id="smtp-port"
                                        v-model.number="form.smtpPort"
                                        type="number"
                                    />
                                    <InputError
                                        :message="form.errors.smtpPort"
                                    />
                                </div>
                            </div>
                            <div class="grid gap-2">
                                <Label for="smtp-username">{{
                                    $t('Username')
                                }}</Label>
                                <Input
                                    id="smtp-username"
                                    v-model="form.smtpUsername"
                                />
                                <InputError
                                    :message="form.errors.smtpUsername"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="smtp-password">{{
                                    $t('Password')
                                }}</Label>
                                <Input
                                    id="smtp-password"
                                    v-model="form.smtpPassword"
                                    type="password"
                                    :placeholder="
                                        settings.hasSmtpPassword
                                            ? $t('Stored — leave blank to keep')
                                            : ''
                                    "
                                    autocomplete="new-password"
                                />
                                <InputError
                                    :message="form.errors.smtpPassword"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="smtp-scheme">{{
                                    $t('Scheme')
                                }}</Label>
                                <NativeSelect
                                    id="smtp-scheme"
                                    v-model="form.smtpScheme"
                                >
                                    <option :value="null">
                                        {{ $t('Automatic') }}
                                    </option>
                                    <option value="smtp">
                                        {{ 'smtp (STARTTLS)' }}
                                    </option>
                                    <option value="smtps">
                                        {{ 'smtps (TLS)' }}
                                    </option>
                                </NativeSelect>
                                <InputError :message="form.errors.smtpScheme" />
                            </div>
                        </template>
                    </CardContent>
                </Card>

                <BounceMailboxCard
                    v-if="form.useCustomTransport"
                    v-model="form.bounce"
                    v-model:enabled="form.useBounceMailbox"
                    mode="brand"
                    :has-password="settings.hasBounceImapPassword"
                    :from-address="form.fromAddress"
                    :test-url="bounceTest(brand.id).url"
                    :errors="bounceErrors(form.errors, 'bounce.')"
                    :allow-unencrypted="allowUnencrypted"
                />
                <Card v-else>
                    <CardHeader>
                        <CardTitle>{{ $t('Bounce mailbox') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="text-sm text-text-muted">
                        {{
                            $t(
                                'This brand sends through the default transport. Bounces are collected by the operator’s bounce mailbox (:status).',
                                {
                                    status: operatorMailboxConfigured
                                        ? $t('set up')
                                        : $t('not set up'),
                                },
                            )
                        }}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Sending quota') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="mail-quota-per-hour">{{
                                    $t('Mail per hour')
                                }}</Label>
                                <Input
                                    id="mail-quota-per-hour"
                                    v-model="form.mailQuotaPerHour"
                                    type="number"
                                    min="1"
                                    :placeholder="String(quotaDefaults.perHour)"
                                />
                                <InputError
                                    :message="form.errors.mailQuotaPerHour"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="mail-quota-per-day">{{
                                    $t('Mail per day')
                                }}</Label>
                                <Input
                                    id="mail-quota-per-day"
                                    v-model="form.mailQuotaPerDay"
                                    type="number"
                                    min="1"
                                    :placeholder="String(quotaDefaults.perDay)"
                                />
                                <InputError
                                    :message="form.errors.mailQuotaPerDay"
                                />
                            </div>
                        </div>
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'Blank means the configured default (:perHour per hour, :perDay per day). Mail over the quota is held and released automatically when the next hour or day begins; urgent mail is never held. Brands without their own SMTP server share one budget, since they send through one account.',
                                    {
                                        perHour: String(quotaDefaults.perHour),
                                        perDay: String(quotaDefaults.perDay),
                                    },
                                )
                            }}
                        </p>
                    </CardContent>
                </Card>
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
