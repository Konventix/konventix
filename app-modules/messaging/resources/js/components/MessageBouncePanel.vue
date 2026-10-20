<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { TableLink } from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { index as suppressionsIndex } from '@/routes/admin/suppressions';
import { bounceKindLabel, bounceSuppressionLabel } from '../lib/labels';

/**
 * The "Bounce" panel of a message's detail page (#562 §8.5): the newest
 * bounces the collector attributed to this delivery, with status code, the
 * full stored diagnostic (≤ 500 characters, server text) and whether the
 * address is suppressed — a link to the Sperrliste for people who may open it.
 */
defineProps<{
    bounces: Konventix.Messaging.Data.MailBounceRowData[];
    canOpenSuppressionList: boolean;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Bounce') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <dl
                v-for="bounce in bounces"
                :key="bounce.id"
                class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm"
            >
                <dt class="text-text-muted">{{ $t('Received') }}</dt>
                <dd>{{ formatDateTime(bounce.receivedAt) }}</dd>
                <dt class="text-text-muted">{{ $t('Kind') }}</dt>
                <dd>{{ bounceKindLabel(bounce.kind) }}</dd>
                <dt class="text-text-muted">{{ $t('Status code') }}</dt>
                <dd class="font-mono">{{ bounce.statusCode ?? '—' }}</dd>
                <dt class="text-text-muted">{{ $t('Diagnosis') }}</dt>
                <dd class="break-words">{{ bounce.diagnostic ?? '—' }}</dd>
                <dt class="text-text-muted">{{ $t('Suppression') }}</dt>
                <dd class="flex flex-wrap items-center gap-2">
                    <span>{{
                        bounceSuppressionLabel(bounce.suppression)
                    }}</span>
                    <TableLink
                        v-if="
                            bounce.suppression === 'live' &&
                            canOpenSuppressionList
                        "
                        :href="suppressionsIndex()"
                    >
                        {{ $t('Go to the suppression list') }}
                    </TableLink>
                </dd>
            </dl>
        </CardContent>
    </Card>
</template>
