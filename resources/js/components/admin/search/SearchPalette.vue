<script setup lang="ts">
// The console's search palette (#677, ADR-0099, D-SRC-02/03): a dialog over the
// page that searches every module's content as you type, built on the shared
// `ui/dialog` and reka's Listbox (no new dependency). Open it from anywhere with
// `useSearchPalette().open(term?)`; the sidebar field does, and so will the
// keyboard shortcut layer.
//
// Keyboard: typing searches after a 300 ms pause (from two characters), the
// arrow keys move through the hits, Enter opens the highlighted one — or searches
// at once when the answer on screen is not for what is typed yet — and Esc closes
// and puts focus back where it was. Menu entries are their own group, filtered
// by the sidebar's rule and shown with no request. A hit on an id sits on top.
import { router } from '@inertiajs/vue3';
import { Search, X } from '@lucide/vue';
import {
    ListboxContent,
    ListboxFilter,
    ListboxGroup,
    ListboxGroupLabel,
    ListboxItem,
    ListboxRoot,
} from 'reka-ui';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import SearchResultRow from '@/components/admin/search/SearchResultRow.vue';
import SearchScopeControl from '@/components/admin/search/SearchScopeControl.vue';
import SearchTypeChips from '@/components/admin/search/SearchTypeChips.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAdminNavigation } from '@/composables/useAdminNavigation';
import { useConsoleSearch } from '@/composables/useConsoleSearch';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { useSearchScopes } from '@/composables/useSearchScopes';
import { PALETTE_GROUP_ROWS, searchPageUrl } from '@/lib/consoleSearch';
import type { SearchGroup, SearchResultRow as Row } from '@/lib/consoleSearch';
import { searchableTerm } from '@/lib/userSearch';

const MENU_ROWS = 5;

const palette = useSearchPalette();
const { admin, groupsFor } = useAdminNavigation();

/** D-SRC-13: a menu hit shows its `g` key only while plain keys work. */
const plainKeys = computed(() => admin.value?.shortcuts !== false);
const scopes = useSearchScopes();
const search = useConsoleSearch(scopes.defaultScope.value);

const listbox = ref<{ highlightFirstItem: () => void } | null>(null);
const activeType = ref<string | null>(null);
const expanded = ref<Set<string>>(new Set());
let navigating = false;

const trimmed = computed(() => search.term.value.trim());
const canSearch = computed(() => searchableTerm(search.term.value) !== null);

/** The answer on screen is not for what is typed: the pause is running or a request is out. */
const stale = computed(
    () =>
        canSearch.value &&
        (search.status.value === 'loading' ||
            (search.answer.value !== null &&
                search.answeredTerm.value !== trimmed.value)),
);

// local-type: a row the palette builds client-side from the navigation menu; the server sends none of it
type MenuHit = {
    key: string;
    label: string;
    group: string;
    url: string;
    shortcut: string | null;
};

const menuHits = computed<MenuHit[]>(() => {
    if (trimmed.value === '') {
        return [];
    }

    return groupsFor(trimmed.value)
        .flatMap((group) =>
            group.items.map(({ item }) => ({
                key: `menu:${item.url}`,
                label: item.label,
                group: group.label,
                url: item.url,
                shortcut: plainKeys.value ? item.shortcut : null,
            })),
        )
        .slice(0, MENU_ROWS);
});

const groups = computed<SearchGroup[]>(() => search.answer.value?.groups ?? []);

/** Hits on the term as an id or number: shown first, once. */
const exactRows = computed<Row[]>(() =>
    groups.value.flatMap((group) => group.results.filter((row) => row.exact)),
);

const shownGroups = computed(() =>
    groups.value
        .filter(
            (group) =>
                activeType.value === null || activeType.value === group.type,
        )
        .map((group) => {
            const rows = group.results.filter((row) => !row.exact);
            const all =
                activeType.value === group.type ||
                expanded.value.has(group.type);

            return {
                group,
                rows: all ? rows : rows.slice(0, PALETTE_GROUP_ROWS),
                more:
                    !all && (rows.length > PALETTE_GROUP_ROWS || group.capped),
            };
        })
        .filter((entry) => entry.rows.length > 0),
);

const total = computed(() => search.answer.value?.total ?? 0);
const nothingFound = computed(
    () =>
        search.status.value === 'done' &&
        !stale.value &&
        total.value === 0 &&
        menuHits.value.length === 0,
);

/** One step wider than the scope searched, offered when it found nothing. */
const widerScope = computed(() => {
    const values = scopes.options.value.map((option) => option.value);
    const index = values.indexOf(search.scope.value);

    return index >= 0 && index < values.length - 1
        ? scopes.options.value[index + 1]
        : null;
});

function countLabel(group: SearchGroup): string {
    return group.capped ? `${group.count}+` : String(group.count);
}

function chooseType(type: string | null): void {
    activeType.value = type;

    if (type !== null) {
        void showAll(type);
    }
}

async function showAll(type: string): Promise<void> {
    const group = groups.value.find((candidate) => candidate.type === type);

    expanded.value = new Set([...expanded.value, type]);

    if (group?.capped) {
        await search.expand(type);
    }
}

function go(url: string): void {
    navigating = true;
    palette.close();
    router.visit(url);
}

function openAsPage(): void {
    navigating = true;
    const url = searchPageUrl(trimmed.value, search.scope.value);

    palette.close();
    router.visit(url);
}

function widen(): void {
    if (widerScope.value !== null) {
        search.scope.value = widerScope.value.value;
    }
}

/**
 * Enter on an answer that is not for the typed text searches now instead of
 * opening a row of the old one. Registered in the capture phase so it runs
 * before the listbox's own Enter.
 */
function onEnter(event: KeyboardEvent): void {
    if (event.isComposing || !canSearch.value) {
        return;
    }

    if (stale.value || search.status.value === 'error') {
        event.preventDefault();
        event.stopImmediatePropagation();
        search.flush();
    }
}

function onOpen(): void {
    navigating = false;
    activeType.value = null;
    expanded.value = new Set();
    search.reset();
    search.scope.value = scopes.defaultScope.value;
    search.term.value = palette.initialTerm.value;

    // The term watcher has queued the pause by now; a term brought in by the
    // sidebar was asked for, so it searches at once.
    void nextTick(() => {
        if (canSearch.value) {
            search.flush();
        }
    });
}

function onClose(): void {
    search.reset();
}

function restoreFocus(event: Event): void {
    event.preventDefault();

    if (!navigating) {
        palette.returnFocusTarget()?.focus();
    }
}

watch(
    palette.isOpen,
    (open) => {
        if (open) {
            onOpen();
        } else {
            onClose();
        }
    },
    { immediate: true },
);

// A new answer: the first hit is ready for Enter, as in the prototype.
watch(
    () => search.answer.value,
    () => {
        activeType.value = null;
        void nextTick(() => listbox.value?.highlightFirstItem());
    },
);

watch([search.scope], () => {
    expanded.value = new Set();
});

let off: (() => void) | null = null;

// The palette lives in the persistent layout, so a visit that lands closes it.
onMounted(() => {
    off = router.on('navigate', () => palette.close());
});

onUnmounted(() => off?.());
</script>

<template>
    <Dialog v-model:open="palette.isOpen.value">
        <DialogContent
            :show-close-button="false"
            data-test="search-palette"
            class="top-0 left-0 flex h-dvh max-h-dvh w-full max-w-none translate-x-0 translate-y-0 flex-col gap-0 overflow-hidden rounded-none p-0 sm:top-[10vh] sm:left-1/2 sm:h-auto sm:max-h-[78vh] sm:max-w-2xl sm:-translate-x-1/2 sm:rounded-overlays"
            @close-auto-focus="restoreFocus"
        >
            <DialogTitle class="sr-only">{{
                $t('Search everything')
            }}</DialogTitle>
            <DialogDescription class="sr-only">
                {{
                    $t(
                        'Results follow your typing. Use the arrow keys to move, Enter to open, Escape to close.',
                    )
                }}
            </DialogDescription>

            <ListboxRoot
                ref="listbox"
                class="flex min-h-0 flex-1 flex-col"
                highlight-on-hover
            >
                <div
                    class="flex items-center gap-2 border-b border-border px-3 py-2.5"
                >
                    <Search
                        class="size-4 shrink-0 text-text-muted"
                        aria-hidden="true"
                    />
                    <ListboxFilter
                        v-model="search.term.value"
                        auto-focus
                        data-test="search-input"
                        :placeholder="$t('Search everything…')"
                        :aria-label="$t('Search everything')"
                        autocomplete="off"
                        enterkeyhint="search"
                        class="min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-text-muted sm:text-sm"
                        @keydown.enter.capture="onEnter"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        data-test="search-close"
                        :aria-label="$t('Close')"
                        @click="palette.close()"
                    >
                        <X />
                    </Button>
                </div>

                <div
                    v-if="
                        canSearch &&
                        (scopes.options.value.length > 1 || groups.length > 1)
                    "
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-border px-3 py-2"
                >
                    <SearchScopeControl
                        v-model="search.scope.value"
                        :options="scopes.options.value"
                    />
                    <SearchTypeChips
                        :model-value="activeType"
                        :groups="groups"
                        @update:model-value="chooseType"
                    />
                </div>

                <ListboxContent
                    class="min-h-0 flex-1 overflow-y-auto px-3 py-2"
                    :class="{ 'opacity-60': stale && groups.length > 0 }"
                    :aria-busy="stale"
                    data-test="search-results"
                >
                    <ListboxGroup
                        v-if="exactRows.length > 0 && activeType === null"
                        class="mb-3 rounded-md border border-primary p-2"
                        data-test="group-exact"
                    >
                        <ListboxGroupLabel
                            class="px-1 pb-1 text-xs font-semibold text-text-muted"
                        >
                            {{ $t('Exact match') }}
                        </ListboxGroupLabel>
                        <ListboxItem
                            v-for="row in exactRows"
                            :key="`result:${row.type}:${row.id}`"
                            :value="`result:${row.type}:${row.id}`"
                            class="flex cursor-default rounded-md px-2 py-1.5 outline-none select-none data-[highlighted]:bg-subtle"
                            data-test="result"
                            @select="go(row.url)"
                        >
                            <SearchResultRow :row="row" :term="trimmed" />
                        </ListboxItem>
                    </ListboxGroup>

                    <ListboxGroup
                        v-if="menuHits.length > 0 && activeType === null"
                        class="mb-3"
                        data-test="group-menu"
                    >
                        <ListboxGroupLabel
                            class="flex justify-between px-1 pb-1 text-xs font-semibold text-text-muted"
                        >
                            <span>{{ $t('Menu') }}</span>
                            <span class="tabular-nums">{{
                                menuHits.length
                            }}</span>
                        </ListboxGroupLabel>
                        <ListboxItem
                            v-for="hit in menuHits"
                            :key="hit.key"
                            :value="hit.key"
                            class="flex cursor-default items-baseline justify-between gap-3 rounded-md px-2 py-1.5 text-sm outline-none select-none data-[highlighted]:bg-subtle"
                            data-test="menu-hit"
                            @select="go(hit.url)"
                        >
                            <span
                                class="min-w-0 font-medium [overflow-wrap:anywhere]"
                                >{{ hit.label }}</span
                            >
                            <span
                                class="flex shrink-0 items-center gap-2 text-xs text-text-muted"
                                >{{ hit.group }}
                                <kbd
                                    v-if="hit.shortcut"
                                    class="rounded border border-border px-1"
                                    data-test="menu-hit-shortcut"
                                    aria-hidden="true"
                                    >{{ `g ${hit.shortcut}` }}</kbd
                                ></span
                            >
                        </ListboxItem>
                    </ListboxGroup>

                    <ListboxGroup
                        v-for="entry in shownGroups"
                        :key="entry.group.type"
                        class="mb-3"
                        :data-test="`group-${entry.group.type}`"
                    >
                        <ListboxGroupLabel
                            class="flex items-baseline justify-between gap-2 border-b border-border px-1 pb-1 text-xs font-semibold text-text-muted"
                        >
                            <span
                                >{{ entry.group.label }}
                                <span class="tabular-nums">{{
                                    countLabel(entry.group)
                                }}</span></span
                            >
                            <button
                                v-if="entry.more"
                                type="button"
                                class="text-xs font-normal text-text underline underline-offset-2 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                :data-test="`all-${entry.group.type}`"
                                @click="chooseType(entry.group.type)"
                            >
                                {{
                                    $t('All :count', {
                                        count: countLabel(entry.group),
                                    })
                                }}
                            </button>
                        </ListboxGroupLabel>
                        <ListboxItem
                            v-for="row in entry.rows"
                            :key="`result:${row.type}:${row.id}`"
                            :value="`result:${row.type}:${row.id}`"
                            class="flex cursor-default rounded-md px-2 py-1.5 outline-none select-none data-[highlighted]:bg-subtle"
                            data-test="result"
                            @select="go(row.url)"
                        >
                            <SearchResultRow :row="row" :term="trimmed" />
                        </ListboxItem>
                    </ListboxGroup>

                    <p
                        v-if="!canSearch"
                        class="py-6 text-sm text-text-muted"
                        data-test="search-hint"
                    >
                        {{
                            $t(
                                'Type at least two characters to search everything.',
                            )
                        }}
                    </p>
                    <p
                        v-else-if="
                            search.status.value === 'loading' &&
                            groups.length === 0 &&
                            menuHits.length === 0
                        "
                        class="py-6 text-sm text-text-muted"
                        role="status"
                        data-test="search-loading"
                    >
                        {{ $t('Searching…') }}
                    </p>
                    <div
                        v-else-if="search.status.value === 'error'"
                        class="py-6 text-sm"
                        role="alert"
                        data-test="search-error"
                    >
                        <p>
                            {{
                                $t(
                                    'The search failed. Your text is still here: try again.',
                                )
                            }}
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="mt-2"
                            data-test="search-retry"
                            @click="search.retry()"
                        >
                            {{ $t('Try again') }}
                        </Button>
                    </div>
                    <div
                        v-else-if="nothingFound"
                        class="py-6 text-sm text-text-muted"
                        role="status"
                        data-test="search-empty"
                    >
                        <p>
                            {{
                                $t('Nothing found for “:term”.', {
                                    term: trimmed,
                                })
                            }}
                        </p>
                        <Button
                            v-if="widerScope"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="mt-2"
                            data-test="search-wider"
                            @click="widen"
                        >
                            {{
                                $t('Search in :scope', {
                                    scope: widerScope.label,
                                })
                            }}
                        </Button>
                        <p v-else class="mt-1">
                            {{
                                $t(
                                    'Check the spelling, or try part of a name or a number.',
                                )
                            }}
                        </p>
                    </div>
                    <p
                        v-if="search.answer.value?.incomplete && !stale"
                        class="pb-2 text-xs text-warning"
                        role="status"
                        data-test="search-incomplete"
                    >
                        {{
                            $t(
                                'Some results could not be loaded. Search again to retry.',
                            )
                        }}
                    </p>
                </ListboxContent>

                <div
                    class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-border px-3 py-2 text-xs text-text-muted"
                >
                    <span class="hidden sm:inline"
                        ><kbd class="rounded border border-border px-1">{{
                            '↑'
                        }}</kbd>
                        <kbd class="rounded border border-border px-1">{{
                            '↓'
                        }}</kbd>
                        {{ $t('move') }}</span
                    >
                    <span class="hidden sm:inline"
                        ><kbd class="rounded border border-border px-1">{{
                            '↵'
                        }}</kbd>
                        {{ $t('open') }}</span
                    >
                    <span class="hidden sm:inline"
                        ><kbd class="rounded border border-border px-1">{{
                            'esc'
                        }}</kbd>
                        {{ $t('close') }}</span
                    >
                    <span class="sr-only" role="status" aria-live="polite">
                        <template
                            v-if="search.status.value === 'done' && !stale"
                            >{{
                                $t(':count results', { count: String(total) })
                            }}</template
                        >
                    </span>
                    <button
                        type="button"
                        class="ml-auto text-xs text-text underline underline-offset-2 outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                        data-test="search-open-page"
                        :disabled="!canSearch"
                        @click="openAsPage"
                    >
                        {{ $t('Open as a page') }}
                    </button>
                </div>
            </ListboxRoot>
        </DialogContent>
    </Dialog>
</template>
