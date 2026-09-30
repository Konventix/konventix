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
import { searchableTerm, USER_SEARCH_DEBOUNCE_MS } from '@/lib/userSearch';
import { users as searchUsers } from '@/routes/admin/roles';

/**
 * Type-ahead over the accounts the signed-in console user may reach (#377).
 * The picked account's ULID goes out through `v-model`; typing again after a
 * pick clears it, so a stale id is never submitted under different text.
 */
type Hit = { id: string; name: string; email: string };

const props = defineProps<{ id: string; modelValue: string }>();
const emit = defineEmits<{ 'update:modelValue': [id: string] }>();

const picked = ref<Hit | null>(null);
const searchTerm = ref('');
const hits = ref<Hit[]>([]);
const open = ref(false);
let sequence = 0;
let controller: AbortController | null = null;

async function runSearch(term: string): Promise<void> {
    const mine = ++sequence;
    controller?.abort();
    controller = new AbortController();

    try {
        const response = await fetch(searchUsers({ query: { q: term } }).url, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });

        if (!response.ok || mine !== sequence) {
            return;
        }

        hits.value = (await response.json()).users as Hit[];
    } catch {
        // Aborted or offline: the list simply stays as it was.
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
        sequence++;
        controller?.abort();
        hits.value = [];

        return;
    }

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
}

onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <Combobox
        v-model:search-term="searchTerm"
        v-model:open="open"
        :model-value="picked ?? undefined"
        by="id"
        ignore-filter
        :display-value="(hit: Hit) => hit?.name ?? ''"
        @update:model-value="onPick"
    >
        <ComboboxInput
            :id="props.id"
            :placeholder="$t('Search by name or email')"
            autocomplete="off"
        />
        <ComboboxContent>
            <ComboboxEmpty v-if="searchableTerm(searchTerm) !== null">
                {{ $t('No matching accounts') }}
            </ComboboxEmpty>
            <ComboboxEmpty v-else>
                {{ $t('Type at least two characters') }}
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
                        hit.email
                    }}</span>
                </span>
            </ComboboxItem>
        </ComboboxContent>
    </Combobox>
</template>
