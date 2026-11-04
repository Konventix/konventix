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
import { destroy } from '@/routes/admin/connected-apps';

type App = {
    id: string;
    name: string;
    redirectHost: string;
    connectedAt: string | null;
    lastUsedAt: string | null;
};

/**
 * Connected applications (ADR-0096): the AI clients this person approved.
 * Disconnecting ends the grant at once — the application's next call fails.
 */
defineProps<{ apps: App[] }>();

const form = useForm({});

function disconnect(app: App): void {
    form.delete(destroy({ client: app.id }).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Connected applications')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Connected applications')"
            :description="
                $t(
                    'Applications you approved to work with your rights. Disconnect one and it stops working immediately.',
                )
            "
        />

        <p
            v-if="apps.length === 0"
            class="text-sm text-text-muted"
            data-test="no-apps"
        >
            {{ $t('You have not connected any application.') }}
        </p>

        <Table v-else>
            <TableHeader>
                <TableRow>
                    <TableHead>{{ $t('Application') }}</TableHead>
                    <TableHead>{{ $t('Returns to') }}</TableHead>
                    <TableHead>{{ $t('Connected') }}</TableHead>
                    <TableHead>{{ $t('Last used') }}</TableHead>
                    <TableHead class="w-0" />
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="app in apps" :key="app.id" data-test="app-row">
                    <TableCell class="font-medium break-words">
                        {{ app.name }}
                    </TableCell>
                    <TableCell class="break-all">{{
                        app.redirectHost
                    }}</TableCell>
                    <TableCell>
                        {{
                            app.connectedAt
                                ? formatDateTime(app.connectedAt)
                                : ''
                        }}
                    </TableCell>
                    <TableCell>
                        {{
                            app.lastUsedAt
                                ? formatDateTime(app.lastUsedAt)
                                : $t('Never')
                        }}
                    </TableCell>
                    <TableCell>
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="form.processing"
                            :aria-label="
                                $t('Disconnect :name', { name: app.name })
                            "
                            data-test="disconnect"
                            @click="disconnect(app)"
                        >
                            {{ $t('Disconnect') }}
                        </Button>
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>
    </div>
</template>
