<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import type {
    DataTableFilterDef,
    DataTableFilters,
    Paginated,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import { formatDateTime } from '@/lib/datetime';
import {
    chat as chatServer,
    destroy as destroyServer,
    history as serverHistory,
    index as serversIndex,
    toggle as toggleServer,
} from '@/routes/admin/game-ops/servers';
import { show as showSession } from '@/routes/admin/game-ops/sessions';
import StaticServerDialog from '../../../../components/admin/StaticServerDialog.vue';

/**
 * A brand's static server catalogue (spec B12). The desk picks one of these
 * when it attaches a manual server to a match; nothing is leased from it
 * automatically. The secrets are write-only: a row says whether each is set.
 */
type ServerRow = Konventix.GameOps.Data.StaticServerRowData;

const props = defineProps<{
    servers: Paginated<ServerRow>;
    brands: { id: string; name: string }[];
    games: Konventix.GameOps.Data.GameOptionData[];
    events: Konventix.GameOps.Data.ServerEventOptionData[];
    filters: DataTableFilters & { brand: string | null };
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => serversIndex().url, props.filters);

const dialogOpen = ref(false);
const editing = ref<ServerRow | null>(null);

function openCreate(): void {
    editing.value = null;
    dialogOpen.value = true;
}

function openEdit(row: ServerRow): void {
    editing.value = row;
    dialogOpen.value = true;
}

function toggle(row: ServerRow): void {
    router.post(
        toggleServer(row.id).url,
        { enabled: !row.isEnabled },
        {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ??
                        trans(
                            'Something went wrong on our side. Please try again.',
                        ),
                ),
        },
    );
}

// A refusal (the server is attached to a match) comes back as a validation
// error and is said out loud.
function remove(row: ServerRow): void {
    router.delete(destroyServer(row.id).url, {
        preserveScroll: true,
        onError: (errors) =>
            toast.error(
                Object.values(errors)[0] ??
                    trans(
                        'Something went wrong on our side. Please try again.',
                    ),
            ),
    });
}

const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
    },
]);

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.servers.current_page,
    lastPage: props.servers.last_page,
    total: props.servers.total,
    from: props.servers.from,
    to: props.servers.to,
}));

const columns: ColumnDef<ServerRow>[] = [
    // The edit surface is the dialog, not a page, so the name is a button
    // that reads as the table's links do (D-TBL-03) and opens it.
    col.custom<ServerRow>('name', {
        label: trans('Name'),
        sortable: true,
        cell: (row) =>
            h(
                'button',
                {
                    type: 'button',
                    class: 'self-start rounded-controls font-medium text-text underline decoration-border decoration-1 underline-offset-4 transition-colors hover:decoration-current focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                    onClick: () => openEdit(row),
                },
                row.name,
            ),
    }),
    col.text<ServerRow>('brandName', { label: trans('Brand'), muted: true }),
    col.text<ServerRow>('kind', {
        label: trans('Type'),
        muted: true,
        text: (row) =>
            row.kind === 'minecraft_java'
                ? trans('Minecraft Java')
                : trans('Counter-Strike 2'),
    }),
    col.text<ServerRow>('gameName', {
        label: trans('Game'),
        muted: true,
        text: (row) => row.gameName ?? trans('Any game'),
    }),
    col.text<ServerRow>('host', {
        label: trans('Address'),
        mono: true,
        sortable: true,
        text: (row) => `${row.host}:${row.port}`,
    }),
    col.badge<ServerRow>('isEnabled', {
        label: trans('Status'),
        variant: (row) => (row.isEnabled ? 'default' : 'outline'),
        text: (row) => (row.isEnabled ? trans('Enabled') : trans('Disabled')),
    }),
    col.badge<ServerRow>('status', {
        label: trans('Live status'),
        variant: (row) => (row.status?.online === true ? 'default' : 'outline'),
        text: (row) => {
            if (row.status === null) {
                return trans('Unknown');
            }

            if (!row.status.online) {
                return trans('Offline');
            }

            return row.status.players !== null && row.status.maxPlayers !== null
                ? trans('Online, :players of :max players', {
                      players: String(row.status.players),
                      max: String(row.status.maxPlayers),
                  })
                : trans('Online');
        },
    }),
    col.text<ServerRow>('chatLastLineAt', {
        label: trans('Last chat line'),
        muted: true,
        text: (row) =>
            row.kind !== 'minecraft_java'
                ? '—'
                : row.chatLastLineAt !== null
                  ? formatDateTime(row.chatLastLineAt)
                  : row.chatTokenSet
                    ? trans('None yet')
                    : trans('No token'),
    }),
    col.link<ServerRow>('inUseBy', {
        label: trans('In use'),
        href: (row) =>
            row.inUseSessionId === null
                ? null
                : showSession(row.inUseSessionId),
        text: (row) => row.inUseBy ?? trans('Free'),
    }),
    col.actions<ServerRow>(
        (row) => [
            {
                label: trans('Edit'),
                inline: true,
                onSelect: () => openEdit(row),
            },
            ...(row.kind === 'minecraft_java'
                ? [
                      {
                          label: trans('Chat'),
                          onSelect: () => router.visit(chatServer(row.id).url),
                      },
                  ]
                : []),
            {
                label: trans('History'),
                onSelect: () => router.visit(serverHistory(row.id).url),
            },
            {
                label: row.isEnabled ? trans('Disable') : trans('Enable'),
                onSelect: () => toggle(row),
            },
            {
                label: trans('Delete'),
                destructive: true as const,
                confirm: {
                    title: trans('Delete :name?', { name: row.name }),
                    body: trans(
                        'Matches that used this server keep their history.',
                    ),
                    confirmLabel: trans('Delete'),
                },
                onSelect: () => remove(row),
            },
        ],
        {
            label: (row) => trans('More actions for :name', { name: row.name }),
        },
    ),
];
</script>

<template>
    <Head :title="$t('Game servers')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Game servers')"
            :description="
                $t(
                    'Hand-run servers a brand keeps ready. The desk picks one when it sets a match up; nothing is leased automatically.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search servers…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <Button @click="openCreate">
                    <Plus class="size-4" />
                    {{ $t('New server') }}
                </Button>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="servers-table"
            :columns="columns"
            :data="props.servers.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('servers')"
            :empty="{ message: $t('No servers yet — add the first one.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <StaticServerDialog
            v-model:open="dialogOpen"
            :server="editing"
            :brands="props.brands"
            :games="props.games"
            :events="props.events"
        />
    </div>
</template>
