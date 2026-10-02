<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { MessageSquare, Plus } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { seedSelectionFilter, useDataTable } from '@/composables/useDataTable';
import { preselectBrandId } from '@/lib/selectionFilters';
import {
    edit as editEntry,
    index as contentIndex,
    store as storeEntry,
} from '@/routes/admin/content';
import { index as moderationIndex } from '@/routes/admin/moderation';
import { contentTypeLabel, publicationStateLabel } from '../../../lib/labels';

/**
 * Editorial entries across every brand. Brand, type and state are
 * server-side filters rather than client-side ones, so a page of 15 rows is a
 * page of the 15 rows that matched — the same contract every other console
 * index keeps. Brand defaults to the console selection; there is no event
 * filter yet, because Content has no event read model (see its TODO.md).
 */
type EntryRow = {
    id: string;
    brandName: string;
    title: string;
    slug: string;
    /** Null where the entry is credited to nobody. */
    authorName: string | null;
    type: Konventix.Content.Enums.ContentType;
    state: Konventix.Content.Enums.PublicationState;
    publishedAt: string | null;
    updatedAt: string | null;
    /** Absent while the entry is not live — a draft has no reader-facing page. */
    publicUrl: string | null;
};

interface PaginatedEntries {
    data: EntryRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    entries: PaginatedEntries;
    brands: { id: string; name: string }[];
    types: Konventix.Content.Enums.ContentType[];
    states: Konventix.Content.Enums.PublicationState[];
    filters: DataTableFilters & {
        brand: string | null;
        type: string | null;
        state: string | null;
    };
    pendingComments: number;
}>();

const selection = useConsoleSelection();

// `seedSelectionFilter` carries a cleared filter forward as `all` — but only
// when the shell has a pick to have cleared.
const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => contentIndex().url, {
        ...props.filters,
        brand: seedSelectionFilter(
            props.filters.brand,
            selection.value?.brandId,
        ),
    });

/**
 * The brand filter defaults to the console selection; `clearValue: 'all'`
 * makes "All brands" survive the next visit instead of falling back to the
 * selection again. Type and state have no default, so they clear to nothing.
 */
const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
        clearValue: 'all',
    },
    {
        name: 'type',
        label: trans('Types'),
        value: props.filters.type,
        options: props.types.map((type) => ({
            value: type,
            label: contentTypeLabel(type),
        })),
    },
    {
        name: 'state',
        label: trans('States'),
        value: props.filters.state,
        options: props.states.map((state) => ({
            value: state,
            label: publicationStateLabel(state),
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
    currentPage: props.entries.current_page,
    lastPage: props.entries.last_page,
    total: props.entries.total,
    from: props.entries.from,
    to: props.entries.to,
}));

const stateVariants: Record<
    Konventix.Content.Enums.PublicationState,
    BadgeVariants['variant']
> = {
    draft: 'outline',
    scheduled: 'secondary',
    published: 'default',
    unpublished: 'destructive',
    archived: 'outline',
};

const columns: ColumnDef<EntryRow>[] = [
    col.primary<EntryRow>('title', {
        label: trans('Title'),
        href: (entry) => editEntry(entry.id),
        sortable: true,
        sub: (entry) => entry.slug,
    }),
    // The slug line above cannot also be a link, so the reader-facing page
    // (live entries only) gets its own cell.
    col.link<EntryRow>('publicUrl', {
        label: trans('Public page'),
        href: (entry) => entry.publicUrl,
        text: () => trans('View page'),
        external: true,
    }),
    col.text<EntryRow>('type', {
        label: trans('Type'),
        sortable: true,
        muted: true,
        text: (entry) => contentTypeLabel(entry.type),
    }),
    col.badge<EntryRow>('state', {
        label: trans('State'),
        sortable: true,
        variant: (entry) => stateVariants[entry.state] ?? 'outline',
        text: (entry) => publicationStateLabel(entry.state),
    }),
    col.text<EntryRow>('brandName', {
        label: trans('Brand'),
        muted: true,
    }),
    col.text<EntryRow>('authorName', {
        label: trans('Author'),
        muted: true,
        text: (entry) => entry.authorName ?? '—',
    }),
    col.date<EntryRow>('publishedAt', {
        label: trans('Published'),
        sortable: true,
        sortKey: 'published_at',
    }),
];

const open = ref(false);

const form = useForm({
    brand_id: preselectBrandId(props.brands, selection.value?.brandId),
    type: 'news',
    title: '',
    slug: '',
    teaser: null as string | null,
    body: null as string | null,
    audience: 'everyone',
    urgency: null as string | null,
    eventId: null as string | null,
    commentsEnabled: false,
});

/**
 * The slug follows the title until someone types their own; after that the
 * field is theirs. An editor renaming a headline should not silently break a
 * published URL, so this only ever fills a slug that is still untouched.
 */
const slugTouched = ref(false);

watch(
    () => form.title,
    (title) => {
        if (!slugTouched.value) {
            form.slug = title
                .toLowerCase()
                .normalize('NFKD')
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }
    },
);

function submit(): void {
    form.post(storeEntry().url, {
        onSuccess: () => {
            form.reset();
            slugTouched.value = false;
            open.value = false;
        },
    });
}
</script>

<template>
    <Head :title="$t('Content')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Content')"
            :description="
                $t('News, announcements and editorial pages across every brand')
            "
        >
            <Button variant="outline" as-child>
                <Link
                    :href="moderationIndex({ query: { kind: 'pending' } }).url"
                >
                    <MessageSquare class="size-4" />
                    {{ $t('Comments') }}
                    <span
                        v-if="props.pendingComments > 0"
                        class="ml-1 inline-flex min-w-5 justify-center rounded-full bg-warning/15 px-1.5 text-xs font-medium text-warning"
                    >
                        {{ props.pendingComments }}
                    </span>
                </Link>
            </Button>
        </AdminPageHeader>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search title or slug…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <Dialog v-model:open="open">
                    <DialogTrigger as-child>
                        <Button>
                            <Plus class="size-4" />
                            {{ $t('New entry') }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent class="max-h-[85vh] overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>{{ $t('Create entry') }}</DialogTitle>
                        </DialogHeader>
                        <form
                            class="flex flex-col gap-4"
                            @submit.prevent="submit"
                        >
                            <div class="grid gap-2">
                                <Label for="entry-brand">{{
                                    $t('Brand')
                                }}</Label>
                                <Select v-model="form.brand_id">
                                    <SelectTrigger id="entry-brand">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="brand in props.brands"
                                            :key="brand.id"
                                            :value="brand.id"
                                        >
                                            {{ brand.name }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError :message="form.errors.brand_id" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="entry-type">{{ $t('Type') }}</Label>
                                <Select v-model="form.type">
                                    <SelectTrigger id="entry-type">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="type in props.types"
                                            :key="type"
                                            :value="type"
                                        >
                                            {{ contentTypeLabel(type) }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError :message="form.errors.type" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="entry-title">{{
                                    $t('Title')
                                }}</Label>
                                <Input id="entry-title" v-model="form.title" />
                                <InputError :message="form.errors.title" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="entry-slug">{{ $t('Slug') }}</Label>
                                <Input
                                    id="entry-slug"
                                    v-model="form.slug"
                                    @input="slugTouched = true"
                                />
                                <InputError :message="form.errors.slug" />
                            </div>
                            <p class="text-sm text-text-muted">
                                {{
                                    $t(
                                        'New entries start as drafts — write the body on the next screen, then publish from there.',
                                    )
                                }}
                            </p>
                            <Button type="submit" :disabled="form.processing">
                                {{ $t('Create') }}
                            </Button>
                        </form>
                    </DialogContent>
                </Dialog>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="content-table"
            :columns="columns"
            :data="props.entries.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('entries')"
            :empty="{ message: $t('No entries yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
