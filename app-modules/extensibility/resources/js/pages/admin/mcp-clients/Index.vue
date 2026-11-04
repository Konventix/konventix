<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import { block } from '@/routes/admin/mcp-clients';

type Client = {
    id: string;
    name: string;
    redirectHost: string;
    people: number;
    blocked: boolean;
    lastUsedAt: string | null;
};

/**
 * MCP clients (ADR-0096): every application anyone approved on this
 * instance's MCP server. Blocking is final for the client — every grant to it
 * ends now and the next call of every person using it fails; it can only
 * register again, and each person must approve again.
 */
defineProps<{ clients: Client[] }>();

const form = useForm({});

function blockClient(client: Client): void {
    form.post(block({ client: client.id }).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('MCP clients')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('MCP clients')"
            :description="
                $t(
                    'Applications that people approved to work with their rights through the MCP server. Block one and every grant to it ends immediately.',
                )
            "
        />

        <p
            v-if="clients.length === 0"
            class="text-sm text-text-muted"
            data-test="no-clients"
        >
            {{ $t('No application has been approved yet.') }}
        </p>

        <Table v-else>
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Application') }}</TableHead>
                    <TableHead>{{ $t('Returns to') }}</TableHead>
                    <TableHead>{{ $t('People') }}</TableHead>
                    <TableHead>{{ $t('Last used') }}</TableHead>
                    <TableHead class="w-0" />
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow
                    v-for="client in clients"
                    :key="client.id"
                    data-test="client-row"
                >
                    <TableCell class="font-medium break-words">
                        {{ client.name }}
                    </TableCell>
                    <TableCell class="break-all">{{
                        client.redirectHost
                    }}</TableCell>
                    <TableCell>{{ client.people }}</TableCell>
                    <TableCell>
                        {{
                            client.lastUsedAt
                                ? formatDateTime(client.lastUsedAt)
                                : $t('Never')
                        }}
                    </TableCell>
                    <TableCell>
                        <span
                            v-if="client.blocked"
                            class="text-sm text-text-muted"
                        >
                            {{ $t('Blocked') }}
                        </span>
                        <Button
                            v-else
                            variant="outline"
                            size="sm"
                            :disabled="form.processing"
                            :aria-label="
                                $t('Block :name', { name: client.name })
                            "
                            data-test="block"
                            @click="blockClient(client)"
                        >
                            {{ $t('Block') }}
                        </Button>
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>
    </div>
</template>
