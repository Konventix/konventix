<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { bounceTest } from '@/routes/admin/mail-settings';
import { bounceErrors } from '../../lib/bounceMailbox';
import type { BounceMailboxFields } from '../../lib/bounceMailbox';
import BounceMailboxCard from './BounceMailboxCard.vue';

/**
 * The bounce part of a brand's mail settings (#562 §8.3): its own mailbox
 * while the brand has its own SMTP, otherwise a note on the operator's
 * mailbox that collects its bounces.
 */
defineProps<{
    brandId: string;
    customTransport: boolean;
    fromAddress: string | null;
    errors: Record<string, string | undefined>;
    settings: { hasBounceImapPassword: boolean };
    operatorMailboxConfigured: boolean;
    allowUnencrypted: boolean;
}>();

const bounce = defineModel<BounceMailboxFields>({ required: true });
const enabled = defineModel<boolean>('enabled', { required: true });
</script>

<template>
    <BounceMailboxCard
        v-if="customTransport"
        v-model="bounce"
        v-model:enabled="enabled"
        mode="brand"
        :has-password="settings.hasBounceImapPassword"
        :from-address="fromAddress"
        :test-url="bounceTest(brandId).url"
        :errors="bounceErrors(errors, 'bounce.')"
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
</template>
