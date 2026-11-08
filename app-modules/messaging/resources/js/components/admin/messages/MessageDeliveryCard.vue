<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';
import {
    index as messagesIndex,
    show as showMessage,
} from '@/routes/admin/messages';
import { channelLabel, messageStatusReasonLabel } from '../../../lib/labels';
import MessageRecipient from '../../MessageRecipient.vue';

/** The delivery facts of one logged message. */
defineProps<{ message: Konventix.Messaging.Data.MessageLogDetailData }>();
</script>

<template>
    <Card class="min-w-0 xl:col-span-2">
        <CardHeader>
            <CardTitle>{{ $t('Delivery') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <dl
                class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm"
            >
                <dt class="text-text-muted">{{ $t('Channel') }}</dt>
                <dd>{{ channelLabel(message.channel) }}</dd>
                <dt class="text-text-muted">{{ $t('Template') }}</dt>
                <dd class="font-mono text-xs">
                    {{ message.templateKey }}
                </dd>
                <dt class="text-text-muted">{{ $t('Topic') }}</dt>
                <dd>{{ message.topicKey ?? '—' }}</dd>
                <dt class="text-text-muted">{{ $t('Recipient') }}</dt>
                <dd class="wrap-anywhere">
                    <MessageRecipient
                        :recipient-name="message.recipientName"
                        :recipient-username="message.recipientUsername"
                        :recipient-url="message.recipientUrl"
                        :recipient-email="message.recipientEmail"
                        :recipient-id="message.recipientId"
                    />
                </dd>
                <dt class="text-text-muted">{{ $t('Urgent') }}</dt>
                <dd>{{ message.urgent ? $t('Yes') : $t('No') }}</dd>
                <dt class="text-text-muted">{{ $t('Attempts') }}</dt>
                <dd>{{ message.attempts }}</dd>
                <dt class="text-text-muted">{{ $t('Queued') }}</dt>
                <dd>
                    <time :datetime="message.queuedAt">{{
                        formatDateTime(message.queuedAt)
                    }}</time>
                </dd>
                <dt class="text-text-muted">{{ $t('Sent') }}</dt>
                <dd>
                    <time v-if="message.sentAt" :datetime="message.sentAt">{{
                        formatDateTime(message.sentAt)
                    }}</time>
                    <template v-else>—</template>
                </dd>
                <dt class="text-text-muted">{{ $t('Failed') }}</dt>
                <dd>
                    <time
                        v-if="message.failedAt"
                        :datetime="message.failedAt"
                        >{{ formatDateTime(message.failedAt) }}</time
                    >
                    <template v-else>—</template>
                </dd>
                <dt class="text-text-muted">{{ $t('Provider id') }}</dt>
                <dd class="font-mono text-xs">
                    {{ message.providerMessageId ?? '—' }}
                </dd>
                <template v-if="message.statusReason">
                    <dt class="text-text-muted">{{ $t('Reason') }}</dt>
                    <dd>
                        {{ messageStatusReasonLabel(message.statusReason) }}
                    </dd>
                </template>
                <template v-if="message.correlationKey">
                    <dt class="text-text-muted">{{ $t('Wave') }}</dt>
                    <dd>
                        <a
                            :href="
                                messagesIndex({
                                    query: {
                                        correlation: message.correlationKey,
                                        brand: 'all',
                                    },
                                }).url
                            "
                            class="font-mono text-xs underline-offset-4 hover:underline"
                        >
                            {{ message.correlationKey }}
                        </a>
                    </dd>
                </template>
                <template v-if="message.resentFromId">
                    <dt class="text-text-muted">
                        {{ $t('Resent from') }}
                    </dt>
                    <dd>
                        <a
                            :href="showMessage(message.resentFromId).url"
                            class="underline-offset-4 hover:underline"
                        >
                            {{ message.resentFromId }}
                        </a>
                    </dd>
                </template>
            </dl>

            <p
                v-if="message.lastError"
                class="mt-4 rounded-md border border-danger/40 bg-danger/10 p-3 text-sm text-danger"
            >
                {{ message.lastError }}
            </p>
        </CardContent>
    </Card>
</template>
