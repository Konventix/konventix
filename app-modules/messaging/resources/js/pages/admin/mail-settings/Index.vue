<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Badge } from '@/components/ui/badge';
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
import { edit as editMailSettings } from '@/routes/admin/mail-settings';

/**
 * Per-brand sender identity and transport (ADR-0028). A brand without a
 * row sends through the application's default mailer — a legitimate state,
 * shown as such.
 */
type BrandRow = {
    id: string;
    name: string;
    fromName: string | null;
    fromAddress: string | null;
    timezone: string | null;
    customTransport: boolean;
    mailQuotaPerHour: number | null;
    mailQuotaPerDay: number | null;
};

defineProps<{
    brands: BrandRow[];
    /** The console selection: its row comes first and is marked (D-SEL-01). */
    selectedBrandId: string | null;
    quotaDefaults: { perHour: number; perDay: number };
}>();
</script>

<template>
    <Head :title="$t('Mail settings')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Mail settings')"
            :description="
                $t(
                    'Sender identity, transport, sending quota and quiet-hours timezone per brand',
                )
            "
        />

        <Table sticky-first>
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Brand') }}</TableHead>
                    <TableHead>{{ $t('Sender') }}</TableHead>
                    <TableHead>{{ $t('Transport') }}</TableHead>
                    <TableHead>{{ $t('Timezone') }}</TableHead>
                    <TableHead>{{ $t('Quota') }}</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="brand in brands" :key="brand.id">
                    <TableCell>
                        <TableLink
                            variant="primary"
                            :href="editMailSettings(brand.id)"
                        >
                            {{ brand.name }}
                        </TableLink>
                        <Badge
                            v-if="brand.id === selectedBrandId"
                            variant="outline"
                            class="ml-2"
                        >
                            {{ $t('Selected') }}
                        </Badge>
                    </TableCell>
                    <TableCell>
                        <template v-if="brand.fromAddress">
                            {{ brand.fromName }}
                            <span class="text-text-muted">
                                &lt;{{ brand.fromAddress }}&gt;
                            </span>
                        </template>
                        <span v-else class="text-text-muted">
                            {{ $t('Application default') }}
                        </span>
                    </TableCell>
                    <TableCell>
                        <Badge
                            :variant="
                                brand.customTransport ? 'default' : 'secondary'
                            "
                        >
                            {{
                                brand.customTransport
                                    ? $t('Own SMTP')
                                    : $t('Default mailer')
                            }}
                        </Badge>
                    </TableCell>
                    <TableCell class="text-text-muted">
                        {{ brand.timezone ?? '—' }}
                    </TableCell>
                    <TableCell>
                        {{
                            $t(':perHour/h · :perDay/d', {
                                perHour: String(
                                    brand.mailQuotaPerHour ??
                                        quotaDefaults.perHour,
                                ),
                                perDay: String(
                                    brand.mailQuotaPerDay ??
                                        quotaDefaults.perDay,
                                ),
                            })
                        }}
                        <span
                            v-if="
                                brand.mailQuotaPerHour === null &&
                                brand.mailQuotaPerDay === null
                            "
                            class="text-text-muted"
                            >{{ $t('(default)') }}</span
                        >
                    </TableCell>
                </TableRow>
                <TableEmpty
                    v-if="brands.length === 0"
                    :colspan="5"
                    :message="$t('No brands yet.')"
                />
            </TableBody>
        </Table>
    </div>
</template>
