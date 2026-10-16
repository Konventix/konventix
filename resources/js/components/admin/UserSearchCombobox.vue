<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core';
import { onBeforeUnmount, ref, watch } from 'vue';
import {
    Combobox,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
} from '@/components/ui/combobox';
import {
    createLatestGuard,
    searchableTerm,
    termStillCurrent,
    USER_SEARCH_DEBOUNCE_MS,
} from '@/lib/userSearch';
import { users as searchUsers } from '@/routes/admin/roles';

/**
 * Type-ahead over the accounts the signed-in console user may reach (#377).
 * The picked account's ULID goes out through `v-model`; typing again after a
 * pick clears it, so a stale id is never submitted under different text.
 */
type Hit = {
    id: string;
    name: string;
    email: string;
    username: string;
    /** Set by searches that warn about reach (escalation settings). */
    lacksAccess?: string[];
};

const props = withDefaults(
    defineProps<{
        id: string;
        modelValue: string;
        /** Where to search; the role-assignment search by default. */
        searchUrl?: (term: string) => string;
        /**
         * Empty the field after a pick, for "add to a list" callers that
         * take the hit through `pick`; the roles page keeps the name.
         */
        clearOnPick?: boolean;
    }>(),
    {
        clearOnPick: false,
        searchUrl: (term: string) => searchUsers({ query: { q: term } }).url,
    },
);
const emit = defineEmits<{
    'update:modelValue': [id: string];
    /** The chosen hit in full, for callers that show the name afterwards. */
    pick: [hit: Hit];
}>();

const picked = ref<Hit | null>(null);
const searchTerm = ref('');
const hits = ref<Hit[]>([]);
const open = ref(false);
const guard = createLatestGuard();
const status = ref<'idle' | 'loading' | 'done' | 'error'>('idle');
let controller: AbortController | null = null;

async function runSearch(term: string): Promise<void> {
    // The debounce may have queued this before the input changed again.
    if (!termStillCurrent(term, searchTerm.value)) {
        return;
    }

    const ticket = guard.begin();
    controller?.abort();
    controller = new AbortController();
    status.value = 'loading';

    try {
        const response = await fetch(props.searchUrl(term), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });

        if (!guard.isLatest(ticket)) {
            return;
        }

        if (!response.ok) {
            hits.value = [];
            status.value = 'error';

            return;
        }

        const body = await response.json();

        if (!guard.isLatest(ticket)) {
            return;
        }

        hits.value = body.users as Hit[];
        status.value = 'done';
    } catch {
        // Aborted means a newer search owns the state; anything else is an error.
        if (guard.isLatest(ticket)) {
            hits.value = [];
            status.value = 'error';
        }
    }
}

const debouncedSearch = useDebounceFn(runSearch, USER_SEARCH_DEBOUNCE_MS);

watch(searchTerm, (raw) => {
    // Picking a hit makes the input show its name; that is not a new query.
    if (picked.value !== null && raw === picked.value.name) {
        return;
    }

    if (picked.value !== null) {
        picked.value = null;
        emit('update:modelValue', '');
    }

    const term = searchableTerm(raw);

    if (term === null) {
        guard.invalidate();
        controller?.abort();
        hits.value = [];
        status.value = 'idle';

        return;
    }

    // Show "Searching…" during the debounce, not the too-short hint.
    status.value = 'loading';
    void debouncedSearch(term);
});

watch(
    () => props.modelValue,
    (value) => {
        // The parent reset the form after a successful assignment.
        if (value === '' && picked.value !== null) {
            picked.value = null;
            searchTerm.value = '';
            hits.value = [];
        }
    },
);

function onPick(hit: unknown): void {
    picked.value = (hit as Hit | null) ?? null;
    emit('update:modelValue', picked.value?.id ?? '');

    if (picked.value === null) {
        return;
    }

    emit('pick', picked.value);

    if (props.clearOnPick) {
        // The root takes `picked` as `null`, never `undefined`: an undefined
        // model leaves reka-ui uncontrolled and it would write the name back.
        // `picked` first: the term watcher would read a changed term with a
        // pick as an edit and emit an empty model value.
        picked.value = null;
        open.value = false;
        searchTerm.value = '';
        hits.value = [];
        status.value = 'idle';
    }
}

onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <Combobox
        v-model:open="open"
        :model-value="picked"
        by="id"
        ignore-filter
        @update:model-value="onPick"
    >
        <ComboboxInput
            v-model="searchTerm"
            :display-value="(hit: Hit) => hit?.name ?? ''"
            :id="props.id"
            :placeholder="$t('Search by name, email or username')"
            autocomplete="off"
        />
        <ComboboxContent>
            <ComboboxEmpty v-if="status === 'idle'">
                {{ $t('Type at least two characters') }}
            </ComboboxEmpty>
            <ComboboxEmpty v-else-if="status === 'loading'">
                {{ $t('Searching…') }}
            </ComboboxEmpty>
            <ComboboxEmpty v-else-if="status === 'error'" role="alert">
                {{ $t('The search failed — try again.') }}
            </ComboboxEmpty>
            <ComboboxEmpty v-else>
                {{ $t('No matching accounts') }}
            </ComboboxEmpty>
            <ComboboxItem
                v-for="hit in hits"
                :key="hit.id"
                :value="hit"
                :text-value="hit.name"
            >
                <span class="flex min-w-0 flex-col">
                    <span class="truncate">{{ hit.name }}</span>
                    <span class="truncate text-xs text-text-muted">{{
                        `@${hit.username} · ${hit.email}`
                    }}</span>
                </span>
            </ComboboxItem>
        </ComboboxContent>
    </Combobox>
</template>
