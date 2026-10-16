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
import { users as couponUsers } from '@/routes/admin/coupons';

/**
 * Type-ahead over the accounts of the coupon's brand (coupons spec §9).
 * Emits each picked account; the parent keeps the list. Same guard and
 * debounce as Platform's `UserSearchCombobox` (#377).
 */
export type RecipientHit = {
    id: string;
    name: string;
    email: string;
    username: string;
};

const props = defineProps<{ id: string; couponId: string }>();
const emit = defineEmits<{ pick: [hit: RecipientHit] }>();

const searchTerm = ref('');
const hits = ref<RecipientHit[]>([]);
const open = ref(false);
const guard = createLatestGuard();
const status = ref<'idle' | 'loading' | 'done' | 'error'>('idle');
let controller: AbortController | null = null;

async function runSearch(term: string): Promise<void> {
    if (!termStillCurrent(term, searchTerm.value)) {
        return;
    }

    const ticket = guard.begin();
    controller?.abort();
    controller = new AbortController();
    status.value = 'loading';

    try {
        const response = await fetch(
            couponUsers(props.couponId, { query: { q: term } }).url,
            {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            },
        );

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

        hits.value = body.users as RecipientHit[];
        status.value = 'done';
    } catch {
        if (guard.isLatest(ticket)) {
            hits.value = [];
            status.value = 'error';
        }
    }
}

const debouncedSearch = useDebounceFn(runSearch, USER_SEARCH_DEBOUNCE_MS);

watch(searchTerm, (raw) => {
    const term = searchableTerm(raw);

    if (term === null) {
        guard.invalidate();
        controller?.abort();
        hits.value = [];
        status.value = 'idle';

        return;
    }

    status.value = 'loading';
    void debouncedSearch(term);
});

function onPick(hit: unknown): void {
    if (hit) {
        emit('pick', hit as RecipientHit);
    }

    searchTerm.value = '';
    hits.value = [];
    status.value = 'idle';
}

onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <Combobox
        v-model:open="open"
        :model-value="undefined"
        by="id"
        ignore-filter
        @update:model-value="onPick"
    >
        <ComboboxInput
            v-model="searchTerm"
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
