<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import SearchResultRow from '@/components/admin/search/SearchResultRow.vue';
import SearchScopeControl from '@/components/admin/search/SearchScopeControl.vue';
import SearchTypeChips from '@/components/admin/search/SearchTypeChips.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useSearchScopes } from '@/composables/useSearchScopes';
import { EXPANDED_GROUP_LIMIT, searchPageUrl } from '@/lib/consoleSearch';
import type { SearchGroup, SearchScope } from '@/lib/consoleSearch';

/**
 * The console search as a page (#677, D-SRC-02): what the palette's "Open as a
 * page" opens. The term and the scope live in the URL, like a list's filters, so
 * Back returns to where the person was and a result page can be shared with a
 * colleague who sees only what they may. The answer is the palette's, from the
 * same `ConsoleSearch`; the type chips filter what is loaded, and "All N" asks
 * the server for that one group in full.
 */
const props = defineProps<{
    search: Konventix.Platform.Data.ConsoleSearchData;
    /** Types the server narrowed this answer to (an expanded group); empty is all. */
    types: string[];
}>();

const scopes = useSearchScopes();
const term = ref(props.search.term);
const activeType = ref<string | null>(null);

const scope = computed<SearchScope>({
    get: () => props.search.scope as SearchScope,
    set: (value) => visit(props.search.term, value),
});

const exactRows = computed(() =>
    props.search.groups.flatMap((group) =>
        group.results.filter((row) => row.exact),
    ),
);

const shownGroups = computed(() =>
    props.search.groups
        .filter(
            (group) =>
                activeType.value === null || activeType.value === group.type,
        )
        .map((group) => ({
            group,
            rows: group.results.filter((row) => !row.exact),
        }))
        .filter((entry) => entry.rows.length > 0),
);

const narrowedTo = computed(
    () =>
        props.search.groups.find((group) => props.types.includes(group.type)) ??
        null,
);

function countLabel(group: SearchGroup): string {
    return group.capped ? `${group.count}+` : String(group.count);
}

function visit(
    q: string,
    to: SearchScope,
    types: string[] = [],
    limit?: number,
): void {
    const base = searchPageUrl(q, to);
    const extra = new URLSearchParams();

    types.forEach((type) => extra.append('types[]', type));

    if (limit !== undefined) {
        extra.set('limit', String(limit));
    }

    router.get(
        extra.size > 0 ? `${base}&${extra.toString()}` : base,
        {},
        { replace: true },
    );
}

function submit(): void {
    visit(term.value.trim(), scope.value);
}

function showAll(group: SearchGroup): void {
    if (group.capped) {
        visit(
            props.search.term,
            scope.value,
            [group.type],
            EXPANDED_GROUP_LIMIT,
        );
    } else {
        activeType.value = group.type;
    }
}

function back(): void {
    window.history.back();
}

const wider = computed(() => {
    const values = scopes.options.value.map((option) => option.value);
    const index = values.indexOf(scope.value);

    return index >= 0 && index < values.length - 1
        ? scopes.options.value[index + 1]
        : null;
});
</script>

<template>
    <Head :title="$t('Search')" />

    <div class="flex flex-col gap-5">
        <div>
            <button
                type="button"
                class="mb-2 inline-flex items-center gap-1 text-sm text-text-muted outline-none hover:text-text focus-visible:ring-2 focus-visible:ring-ring"
                data-test="search-back"
                @click="back"
            >
                <ArrowLeft class="size-3.5" aria-hidden="true" />
                {{ $t('Back') }}
            </button>
            <AdminPageHeader
                :title="
                    search.term === ''
                        ? $t('Search everything')
                        : $t('Results for “:term”', { term: search.term })
                "
                :description="
                    search.tooShort
                        ? undefined
                        : $t(':count found', { count: String(search.total) })
                "
            />
        </div>

        <form
            role="search"
            class="flex max-w-xl gap-2"
            @submit.prevent="submit"
        >
            <div class="relative min-w-0 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted"
                    aria-hidden="true"
                />
                <Input
                    v-model="term"
                    type="search"
                    class="pl-8"
                    data-test="search-page-input"
                    :aria-label="$t('Search everything')"
                    :placeholder="$t('Search everything…')"
                    autocomplete="off"
                />
            </div>
            <Button type="submit" data-test="search-page-submit">{{
                $t('Search')
            }}</Button>
        </form>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <SearchScopeControl
                v-model="scope"
                :options="scopes.options.value"
            />
            <SearchTypeChips v-model="activeType" :groups="search.groups" />
        </div>

        <p
            v-if="narrowedTo"
            class="text-sm text-text-muted"
            data-test="search-narrowed"
        >
            {{ $t('Showing all :type.', { type: narrowedTo.label }) }}
            <Link
                :href="searchPageUrl(search.term, scope)"
                replace
                class="text-text underline underline-offset-2"
                >{{ $t('Back to all types') }}</Link
            >
        </p>

        <p
            v-if="search.tooShort"
            class="text-sm text-text-muted"
            data-test="search-hint"
        >
            {{ $t('Type at least two characters to search everything.') }}
        </p>

        <section
            v-if="exactRows.length > 0 && activeType === null"
            class="rounded-md border border-primary p-3"
            data-test="group-exact"
        >
            <h2 class="pb-1 text-xs font-semibold text-text-muted">
                {{ $t('Exact match') }}
            </h2>
            <Link
                v-for="row in exactRows"
                :key="`${row.type}:${row.id}`"
                :href="row.url"
                class="block rounded-md px-2 py-1.5 outline-none hover:bg-subtle focus-visible:ring-2 focus-visible:ring-ring"
                data-test="result"
            >
                <SearchResultRow :row="row" :term="search.term" />
            </Link>
        </section>

        <section
            v-for="entry in shownGroups"
            :key="entry.group.type"
            :data-test="`group-${entry.group.type}`"
        >
            <h2
                class="flex items-baseline justify-between gap-2 border-b border-border pb-1 text-xs font-semibold text-text-muted"
            >
                <span
                    >{{ entry.group.label }}
                    <span class="tabular-nums">{{
                        countLabel(entry.group)
                    }}</span></span
                >
                <button
                    v-if="entry.group.capped && !narrowedTo"
                    type="button"
                    class="text-xs font-normal text-text underline underline-offset-2 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    :data-test="`all-${entry.group.type}`"
                    @click="showAll(entry.group)"
                >
                    {{ $t('All :count', { count: countLabel(entry.group) }) }}
                </button>
            </h2>
            <Link
                v-for="row in entry.rows"
                :key="`${row.type}:${row.id}`"
                :href="row.url"
                class="block rounded-md px-2 py-1.5 outline-none hover:bg-subtle focus-visible:ring-2 focus-visible:ring-ring"
                data-test="result"
            >
                <SearchResultRow :row="row" :term="search.term" />
            </Link>
        </section>

        <div
            v-if="!search.tooShort && search.total === 0"
            class="text-sm text-text-muted"
            role="status"
            data-test="search-empty"
        >
            <p>{{ $t('Nothing found for “:term”.', { term: search.term }) }}</p>
            <Button
                v-if="wider"
                type="button"
                variant="outline"
                size="sm"
                class="mt-2"
                @click="scope = wider.value"
            >
                {{ $t('Search in :scope', { scope: wider.label }) }}
            </Button>
            <p v-else class="mt-1">
                {{
                    $t('Check the spelling, or try part of a name or a number.')
                }}
            </p>
        </div>

        <p
            v-if="search.incomplete"
            class="text-sm text-warning"
            role="status"
            data-test="search-incomplete"
        >
            {{ $t('Some results could not be loaded. Search again to retry.') }}
        </p>
    </div>
</template>
