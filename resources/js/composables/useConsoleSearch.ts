import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import {
    CONSOLE_SEARCH_DEBOUNCE_MS,
    EXPANDED_GROUP_LIMIT,
    searchResultsRequest,
} from '@/lib/consoleSearch';
import type {
    ConsoleSearchAnswer,
    SearchGroup,
    SearchScope,
} from '@/lib/consoleSearch';
import { createLatestGuard, searchableTerm } from '@/lib/userSearch';

export type SearchStatus = 'idle' | 'loading' | 'done' | 'error';

/**
 * The palette's search (#677, D-SRC-03): results follow typing after a 300 ms
 * pause, from two characters, and only the latest answer is applied (the pattern
 * of `UserSearchCombobox` and `lib/userSearch.ts`). Nothing is sent for text
 * shorter than two characters, and a failed search leaves the term where it is
 * and says so (`status === 'error'`).
 *
 * The request is a POST with the term in its body, so the proxy's access log
 * never sees it; the page's `?q=` is the shareable form (D-SRC-02).
 *
 * `flush()` searches at once — Enter, or the palette opening with a term — and
 * `retry()` is the same thing for the error state's button.
 */
export function useConsoleSearch(initialScope: SearchScope = 'all') {
    const term = ref('');
    const scope = ref<SearchScope>(initialScope);
    const answer = shallowRef<ConsoleSearchAnswer | null>(null);
    const status = ref<SearchStatus>('idle');
    const guard = createLatestGuard();
    let controller: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;

    /** The term the shown answer is for, so a stale answer is told apart. */
    const answeredTerm = computed(() => answer.value?.term ?? null);

    async function fetchAnswer(
        query: string,
        types: string[] = [],
        limit?: number,
    ): Promise<ConsoleSearchAnswer> {
        controller?.abort();
        controller = new AbortController();

        const request = searchResultsRequest(query, scope.value, types, limit);
        const xsrf = document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.split('=')[1];

        // gitlab-advanced-sast-exclude — a fixed same-origin Wayfinder route.
        const response = await fetch(request.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
            },
            body: JSON.stringify(request.body),
            signal: controller.signal,
        });

        if (!response.ok) {
            throw new Error(`Search answered ${response.status}`);
        }

        return (await response.json()) as ConsoleSearchAnswer;
    }

    async function execute(): Promise<void> {
        const query = searchableTerm(term.value);

        if (query === null) {
            reset();

            return;
        }

        const ticket = guard.begin();
        status.value = 'loading';

        try {
            const body = await fetchAnswer(query);

            if (!guard.isLatest(ticket)) {
                return;
            }

            answer.value = body;
            status.value = 'done';
        } catch {
            // Aborted means a newer search owns the state; anything else is an error.
            if (guard.isLatest(ticket)) {
                status.value = 'error';
            }
        }
    }

    /**
     * Loads one group in full (D-SRC-03's "All N"): the same search narrowed to
     * the group's type with the larger limit, replacing just that group.
     */
    async function expand(type: string): Promise<void> {
        const current = answer.value;

        if (current === null) {
            return;
        }

        const ticket = guard.begin();

        try {
            const body = await fetchAnswer(
                current.term,
                [type],
                EXPANDED_GROUP_LIMIT,
            );

            if (!guard.isLatest(ticket)) {
                return;
            }

            const fuller = body.groups.find((group) => group.type === type);

            if (fuller !== undefined) {
                answer.value = {
                    ...current,
                    groups: current.groups.map((group: SearchGroup) =>
                        group.type === type ? fuller : group,
                    ),
                };
            }

            status.value = 'done';
        } catch {
            if (guard.isLatest(ticket)) {
                status.value = 'error';
            }
        }
    }

    function clearTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function reset(): void {
        clearTimer();
        guard.invalidate();
        controller?.abort();
        answer.value = null;
        status.value = 'idle';
    }

    function flush(): void {
        clearTimer();
        void execute();
    }

    watch([term, scope], () => {
        clearTimer();

        if (searchableTerm(term.value) === null) {
            reset();

            return;
        }

        // "Searching…" during the pause, not the too-short hint.
        status.value = 'loading';
        timer = setTimeout(() => {
            timer = null;
            void execute();
        }, CONSOLE_SEARCH_DEBOUNCE_MS);
    });

    onBeforeUnmount(reset);

    return {
        term,
        scope,
        answer,
        status,
        answeredTerm,
        flush,
        retry: flush,
        expand,
        reset,
    };
}
