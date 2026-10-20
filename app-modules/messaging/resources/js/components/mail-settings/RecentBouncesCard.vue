<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableLink,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { show as showMessage } from '@/routes/admin/messages';
import { index as suppressionsIndex } from '@/routes/admin/suppressions';
import { bounceKindLabel, bounceSuppressionLabel } from '../../lib/labels';

/**
 * "Letzte Bounces" (#562 §8.3, D17): the 50 newest bounces of the last 30
 * days for this brand, read under the message log's capability — the page
 * renders this card only for people who may read it.
 */
defineProps<{
    bounces: Konventix.Messaging.Data.MailBounceRowData[];
    canOpenSuppressionList: boolean;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Recent bounces') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead scope="col">{{ $t('Received') }}</TableHead>
                        <TableHead scope="col">{{ $t('Address') }}</TableHead>
                        <TableHead scope="col">{{ $t('Kind') }}</TableHead>
                        <TableHead scope="col">{{ $t('Status') }}</TableHead>
                        <TableHead scope="col">{{ $t('Diagnosis') }}</TableHead>
                        <TableHead scope="col">{{ $t('Message') }}</TableHead>
                        <TableHead scope="col">{{
                            $t('Suppression')
                        }}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="bounce in bounces" :key="bounce.id">
                        <TableCell class="whitespace-nowrap text-text-muted">
                            {{ formatDateTime(bounce.receivedAt) }}
                        </TableCell>
                        <TableCell>{{ bounce.address }}</TableCell>
                        <TableCell>{{
                            bounceKindLabel(bounce.kind)
                        }}</TableCell>
                        <TableCell class="font-mono text-xs">
                            {{ bounce.statusCode ?? '—' }}
                        </TableCell>
                        <TableCell class="max-w-xs">
                            <span
                                class="block truncate"
                                :title="bounce.diagnostic ?? ''"
                            >
                                {{ bounce.diagnostic ?? '—' }}
                            </span>
                        </TableCell>
                        <TableCell>
                            <TableLink :href="showMessage(bounce.messageId)">
                                {{ $t('Open in the message log') }}
                            </TableLink>
                        </TableCell>
                        <TableCell>
                            {{ bounceSuppressionLabel(bounce.suppression) }}
                        </TableCell>
                    </TableRow>
                    <TableEmpty
                        v-if="bounces.length === 0"
                        :colspan="7"
                        :message="$t('No bounces received yet.')"
                    />
                </TableBody>
            </Table>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Suppressed addresses get no more mail from this brand. If the address belongs to an account, it is marked undeliverable; the person has to enter a new address at their next login.',
                    )
                }}
            </p>
            <TableLink
                v-if="canOpenSuppressionList"
                :href="suppressionsIndex()"
            >
                {{ $t('Go to the suppression list') }}
            </TableLink>
        </CardContent>
    </Card>
</template>
