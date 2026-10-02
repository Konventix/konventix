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
    TableNumber,
    TableRow,
} from '@/components/ui/table';
import { edit as editStorageSettings } from '@/routes/admin/storage-settings';

/**
 * Which brands keep their media in their own bucket (ADR-0043 point 6). A
 * brand without settings uses the deployment's media disk — the normal case,
 * shown as such rather than as something missing.
 */
type BrandRow = {
    id: string;
    name: string;
    bucket: string | null;
    publicDirect: boolean;
    diskForNewUploads: string;
    itemsInOwnBucket: number;
};

defineProps<{
    brands: BrandRow[];
    deploymentDisk: string;
    /** The console selection: its row comes first and is marked (D-SEL-01). */
    selectedBrandId: string | null;
}>();
</script>

<template>
    <Head :title="$t('Storage')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Storage')"
            :description="
                $t(
                    'Where each brand’s media is kept — the deployment uses “:disk” unless a brand brings its own bucket',
                    { disk: deploymentDisk },
                )
            "
        />

        <Table sticky-first>
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Brand') }}</TableHead>
                    <TableHead>{{ $t('New uploads go to') }}</TableHead>
                    <TableHead>{{ $t('Storage delivery') }}</TableHead>
                    <TableHead align="right">
                        {{ $t('Files in own bucket') }}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="brand in brands" :key="brand.id">
                    <TableCell>
                        <TableLink
                            :href="editStorageSettings(brand.id)"
                            variant="primary"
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
                        <template v-if="brand.bucket">
                            {{ brand.bucket }}
                            <span class="text-text-muted">
                                ({{ $t('own bucket') }})
                            </span>
                        </template>
                        <span v-else class="text-text-muted">
                            {{ deploymentDisk }} ({{ $t('deployment') }})
                        </span>
                    </TableCell>
                    <TableCell>
                        <Badge
                            v-if="brand.bucket"
                            :variant="
                                brand.publicDirect ? 'default' : 'secondary'
                            "
                        >
                            {{
                                brand.publicDirect
                                    ? $t('Public bucket')
                                    : $t('Through the app')
                            }}
                        </Badge>
                        <span v-else class="text-text-muted">—</span>
                    </TableCell>
                    <!-- Existing files keep the disk recorded on their own
                         row, so this can be non-zero even after storage is
                         switched back off. -->
                    <TableCell align="right">
                        <TableNumber :value="brand.itemsInOwnBucket" />
                    </TableCell>
                </TableRow>
                <TableEmpty
                    v-if="brands.length === 0"
                    :colspan="4"
                    :message="$t('No brands yet.')"
                />
            </TableBody>
        </Table>
    </div>
</template>
