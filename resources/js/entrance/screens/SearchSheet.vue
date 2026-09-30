<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { clockOf } from '../lib/clock';
import { t } from '../lib/i18n';
import { isSearchable, latestWins, matchHistory } from '../lib/search';
import type { OfflineHit } from '../lib/search';
import type { ScanHistoryEntry } from '../lib/store';
import { DeviceRejectedError, EntranceApiError } from '../lib/sync';
import type { EntranceApi, OperatorTag } from '../lib/sync';
import { createFieldBurstGuard } from '../lib/wedge';

/**
 * Door search (spec §6.5, D-ENT-04). Online it asks the server and shows
 * names; a tap opens a detail with the checks the guest owes and IN / OUT,
 * and the server's answer goes up as a `verdict`. Offline it says so and
 * matches ticket references in this device's scan history; a hit is handed
 * up as an ordinary scan (`offlineScan`), so the normal offline evaluation
 * decides.
 *
 * **Names live in this component's refs and nowhere else.** Nothing here
 * imports a store writer, results are cleared on unmount and when the page is
 * hidden, and `searchSheet.guard.test.ts` pins that.
 */
const props = defineProps<{
    api: EntranceApi;
    online: boolean;
    operator: OperatorTag;
    history: ScanHistoryEntry[];
}>();

const emit = defineEmits<{
    close: [];
    verdict: [verdict: Konventix.Admission.Data.EntranceVerdictData];
    offlineScan: [token: string, direction: 'in' | 'out'];
    deviceRejected: [token: string];
}>();

type Result = Konventix.Admission.Data.EntranceSearchResultData;
type Status = 'idle' | 'loading' | 'rate_limited';

const DEBOUNCE_MS = 350;

const query = ref('');
const results = ref<Result[]>([]);
const offlineHits = ref<OfflineHit[]>([]);
const status = ref<Status>('idle');
const fellBackOffline = ref(false);
const selected = ref<Result | null>(null);
const selectedHit = ref<OfflineHit | null>(null);
const answers = ref<Record<string, 'confirmed' | 'refused'>>({});
const busy = ref(false);
const actionError = ref<string | null>(null);
const attempt = ref<{ id: string; direction: 'in' | 'out' } | null>(null);
const field = ref<HTMLInputElement | null>(null);

const guard = latestWins();
let controller: AbortController | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
let previouslyFocused: HTMLElement | null = null;

const offline = computed(() => !props.online || fellBackOffline.value);
const searchable = computed(() => isSearchable(query.value));
const allAnswered = computed(
    () =>
        selected.value !== null &&
        selected.value.owedChecks.every(
            (check) => answers.value[check.key] !== undefined,
        ),
);
const canCheckIn = computed(
    () =>
        selected.value !== null &&
        selected.value.state === 'valid' &&
        !selected.value.inside &&
        allAnswered.value,
);
const canCheckOut = computed(
    () => selected.value !== null && selected.value.inside,
);
const needsAnswers = computed(
    () =>
        selected.value !== null &&
        selected.value.state === 'valid' &&
        !selected.value.inside &&
        !allAnswered.value,
);

function clearNames(): void {
    results.value = [];
    offlineHits.value = [];
    selected.value = null;
    selectedHit.value = null;
    answers.value = {};
    attempt.value = null;
    actionError.value = null;
}

async function runSearch(): Promise<void> {
    clearNames();
    // Whatever was in flight is superseded, even when nothing new is sent:
    // its AbortError must not read as a lost connection.
    const isCurrent = guard.begin();
    controller?.abort();

    const typed = query.value.trim();

    if (!isSearchable(typed)) {
        status.value = 'idle';

        return;
    }

    if (!props.online) {
        offlineHits.value = matchHistory(props.history, typed);
        status.value = 'idle';

        return;
    }

    controller = new AbortController();
    status.value = 'loading';
    fellBackOffline.value = false;

    try {
        const found = await props.api.search(
            typed,
            props.operator,
            controller.signal,
        );

        if (!isCurrent()) {
            return;
        }

        results.value = found;
        status.value = 'idle';
    } catch (error) {
        // Superseded (the user kept typing) or stale: not a failure, say nothing.
        if (!isCurrent()) {
            return;
        }

        if (error instanceof DeviceRejectedError) {
            emit('deviceRejected', error.token);

            return;
        }

        if (error instanceof EntranceApiError && error.status === 429) {
            status.value = 'rate_limited';

            return;
        }

        // Anything else, a 15-second timeout included, means the server cannot
        // be reached: fall back to this device's own history and say so.
        fellBackOffline.value = true;
        offlineHits.value = matchHistory(props.history, typed);
        status.value = 'idle';
    }
}

watch(query, () => {
    if (timer !== null) {
        clearTimeout(timer);
    }

    timer = setTimeout(() => void runSearch(), DEBOUNCE_MS);
});

function open(result: Result): void {
    selected.value = result;
    answers.value = {};
    attempt.value = null;
    actionError.value = null;
}

function back(): void {
    selected.value = null;
    selectedHit.value = null;
    actionError.value = null;
}

function answer(key: string, outcome: 'confirmed' | 'refused'): void {
    answers.value = { ...answers.value, [key]: outcome };
}

async function act(direction: 'in' | 'out'): Promise<void> {
    const target = selected.value;

    if (target === null || busy.value) {
        return;
    }

    // One id per (guest, direction) until the server has answered, so a retry
    // after a dropped response is idempotent instead of a second check-in.
    if (attempt.value === null || attempt.value.direction !== direction) {
        attempt.value = { id: crypto.randomUUID(), direction };
    }

    busy.value = true;
    actionError.value = null;

    try {
        const verdict = await props.api.checkInAdmission(
            target.admissionId,
            direction,
            {
                ...props.operator,
                client_scan_id: attempt.value.id,
                scanned_at: new Date().toISOString(),
                conditions_checked:
                    direction === 'in'
                        ? target.owedChecks.map((check) => ({
                              key: check.key,
                              outcome: answers.value[check.key],
                              // Only event answers carry a source; ticket answers keep the ADR-0066 shape.
                              ...(check.source === 'event'
                                  ? { source: 'event' as const }
                                  : {}),
                          }))
                        : [],
            },
        );

        emit('verdict', verdict);
        emit('close');
    } catch (error) {
        if (error instanceof DeviceRejectedError) {
            emit('deviceRejected', error.token);
        } else if (
            error instanceof EntranceApiError &&
            (error.status === 409 || error.status === 422)
        ) {
            // The server knows this id or refused the answers: a retry needs a fresh id.
            attempt.value = null;
            actionError.value =
                error.status === 409
                    ? t('Scan id already used. Try again.')
                    : t('Not recorded. Check the answers and try again.');
        } else if (error instanceof EntranceApiError && error.status === 429) {
            actionError.value = t(
                'Too many searches. Wait a moment and try again.',
            );
        } else {
            actionError.value = t(
                'That did not work. Check the connection and try again.',
            );
        }
    } finally {
        busy.value = false;
    }
}

/** The scan's time on this device's own clock (lib/clock.ts), not a timestamp out of a prop. */
function clockOfHit(hit: OfflineHit): string {
    return clockOf(hit.scannedAt);
}

function actOffline(direction: 'in' | 'out'): void {
    if (selectedHit.value !== null) {
        emit('offlineScan', selectedHit.value.token, direction);
        emit('close');
    }
}

// A hardware scanner keeps reading while the sheet is up; its keystrokes must
// not stay in the search field. Capture phase, like the name tag sheet.
const burst = createFieldBurstGuard<{ query: string }>();

function onKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }

    const { consumed, restore } = burst.push(event.key, event.timeStamp, {
        query: query.value,
    });

    if (consumed) {
        event.preventDefault();
        event.stopPropagation();

        if (restore !== null) {
            query.value = restore.query;
        }
    }
}

function onVisibility(): void {
    if (document.visibilityState === 'hidden') {
        clearNames();
        query.value = '';
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility);
    document.addEventListener('keydown', onKeydown, true);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    field.value?.focus();
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibility);
    document.removeEventListener('keydown', onKeydown, true);
    controller?.abort();

    if (timer !== null) {
        clearTimeout(timer);
    }

    // Names are for the screen only (ADR-0033, amended 2026-09-30).
    results.value = [];
    offlineHits.value = [];
    selected.value = null;
    selectedHit.value = null;
    answers.value = {};
    previouslyFocused?.focus();
});
</script>

<template>
    <section
        class="sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="search-title"
        @keydown.esc="emit('close')"
    >
        <header class="head">
            <h1 id="search-title">{{ $t('Search') }}</h1>
            <button type="button" class="btn" @click="emit('close')">
                {{ $t('Close') }}
            </button>
        </header>

        <p v-if="offline" class="banner" role="status">
            {{ $t('Offline: only ticket codes scanned on this device') }}
        </p>

        <input
            ref="field"
            v-model="query"
            class="field"
            type="search"
            autofocus
            autocomplete="off"
            autocapitalize="none"
            enterkeyhint="search"
            :aria-label="$t('Search')"
            :placeholder="
                offline
                    ? $t('Ticket code, e.g. AB12-CD34')
                    : $t('Name, handle or ticket code')
            "
        />
        <p v-if="!searchable" class="muted">
            {{ $t('Type at least 3 characters') }}
        </p>
        <p v-else-if="status === 'loading'" class="muted" role="status">
            {{ $t('Searching…') }}
        </p>
        <p v-else-if="status === 'rate_limited'" class="notice" role="status">
            {{ $t('Too many searches. Wait a moment and try again.') }}
        </p>
        <p v-else-if="!offline" class="muted" role="status">
            {{
                results.length === 0
                    ? $t('No matching ticket')
                    : $t('Results: :count', { count: String(results.length) })
            }}
        </p>

        <template v-if="selected !== null">
            <button type="button" class="btn" @click="back">
                {{ $t('Back') }}
            </button>
            <div class="identity">
                <strong>{{ selected.displayName ?? $t('Unassigned') }}</strong>
                <span v-if="selected.handle" class="muted"
                    >@{{ selected.handle }}</span
                >
                <span class="muted"
                    >{{ selected.ticketReference }} ·
                    {{ selected.typeLabel }}</span
                >
                <span class="pills">
                    <span class="pill">{{
                        selected.inside ? $t('Inside') : $t('Not inside')
                    }}</span>
                    <span
                        v-if="selected.state === 'revoked'"
                        class="pill bad"
                        >{{ $t('Not valid') }}</span
                    >
                </span>
            </div>
            <ul
                v-if="selected.state === 'valid' && !selected.inside"
                class="list"
            >
                <li
                    v-for="check in selected.owedChecks"
                    :key="check.key"
                    class="check"
                >
                    <strong>{{ check.label }}</strong>
                    <span v-if="check.hint" class="muted">{{
                        check.hint
                    }}</span>
                    <span class="pair">
                        <button
                            type="button"
                            class="btn"
                            :aria-pressed="answers[check.key] === 'confirmed'"
                            @click="answer(check.key, 'confirmed')"
                        >
                            {{ $t('Confirmed') }}
                        </button>
                        <button
                            type="button"
                            class="btn"
                            :aria-pressed="answers[check.key] === 'refused'"
                            @click="answer(check.key, 'refused')"
                        >
                            {{ $t('Not done') }}
                        </button>
                    </span>
                </li>
            </ul>
            <p v-if="selected.state === 'revoked'" class="notice">
                {{ $t('This ticket is not valid.') }}
            </p>
            <p v-else-if="selected.inside" class="notice">
                {{ $t('Already inside.') }}
            </p>
            <p v-else-if="needsAnswers" class="notice">
                {{ $t('Answer every check first') }}
            </p>
            <p v-if="actionError !== null" class="notice" role="alert">
                {{ actionError }}
            </p>
            <div class="pair">
                <button
                    type="button"
                    class="btn primary"
                    :disabled="!canCheckIn || busy"
                    @click="act('in')"
                >
                    {{ $t('Check in') }}
                </button>
                <button
                    type="button"
                    class="btn primary"
                    :disabled="!canCheckOut || busy"
                    @click="act('out')"
                >
                    {{ $t('Check out') }}
                </button>
            </div>
        </template>

        <ul v-else-if="!offline" class="list">
            <li v-for="result in results" :key="result.admissionId">
                <button type="button" class="row" @click="open(result)">
                    <strong>{{
                        result.displayName ?? $t('Unassigned')
                    }}</strong>
                    <span v-if="result.handle" class="muted"
                        >@{{ result.handle }}</span
                    >
                    <span class="muted"
                        >{{ result.ticketReference }} ·
                        {{ result.typeLabel }}</span
                    >
                    <span class="pills">
                        <span class="pill">{{
                            result.inside ? $t('Inside') : $t('Not inside')
                        }}</span>
                        <span
                            v-if="result.state === 'revoked'"
                            class="pill bad"
                            >{{ $t('Not valid') }}</span
                        >
                    </span>
                </button>
            </li>
        </ul>

        <template v-else>
            <ul class="list">
                <li v-for="hit in offlineHits" :key="hit.admissionId">
                    <button
                        type="button"
                        class="row"
                        :aria-pressed="
                            selectedHit?.admissionId === hit.admissionId
                        "
                        @click="selectedHit = hit"
                    >
                        <strong>{{ hit.ticketReference }}</strong>
                        <span class="muted">
                            {{ hit.accepted ? $t('Admitted') : $t('Refused') }}
                            ·
                            {{
                                hit.lastDirection === 'in'
                                    ? $t('In')
                                    : $t('Out')
                            }}
                            ·
                            {{ clockOfHit(hit) }}
                        </span>
                    </button>
                </li>
                <li
                    v-if="
                        searchable &&
                        status === 'idle' &&
                        offlineHits.length === 0
                    "
                    class="muted"
                >
                    {{ $t('No scanned ticket matches') }}
                </li>
            </ul>
            <div v-if="selectedHit !== null" class="pair">
                <button
                    type="button"
                    class="btn primary"
                    @click="actOffline('in')"
                >
                    {{ $t('Check in') }}
                </button>
                <button
                    type="button"
                    class="btn primary"
                    @click="actOffline('out')"
                >
                    {{ $t('Check out') }}
                </button>
            </div>
        </template>
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008); the door bundle carries its own copy of the token definitions. */
.sheet {
    position: fixed;
    inset: 0;
    z-index: 20;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
    padding: 1rem;
    overflow-y: auto;
    background: var(--surface);
    color: var(--text);
    font-family: var(--font-sans);
}
.head {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.head h1 {
    margin: 0;
    font-size: 1.5rem;
}
.muted {
    margin: 0;
    color: var(--text-muted);
    font-size: 0.9rem;
}
.banner,
.notice {
    margin: 0;
    padding: 0.6rem 0.9rem;
    font-weight: 600;
    background: var(--surface-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.field {
    padding: 0.85rem 1rem;
    font-size: 1.1rem;
    color: var(--text);
    background: var(--surface-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.list {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin: 0;
    padding: 0;
    list-style: none;
}
.row,
.check,
.identity {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    width: 100%;
    min-height: 3rem;
    padding: 0.75rem 1rem;
    text-align: left;
    color: var(--text);
    background: var(--surface-raised);
    border: 2px solid var(--border);
    border-radius: var(--radius);
}
.row[aria-pressed='true'] {
    color: var(--on-accent);
    background: var(--accent);
    border-color: var(--accent);
}
.row[aria-pressed='true'] .muted {
    color: var(--on-accent);
}
.pills,
.pair {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
}
.pill {
    padding: 0.15rem 0.6rem;
    font-size: 0.85rem;
    font-weight: 600;
    border: 1px solid var(--border);
    border-radius: 999px;
}
.pill.bad {
    color: var(--danger-contrast);
    background: var(--danger);
    border-color: var(--danger);
}
.btn {
    min-height: 3rem;
    padding: 0 1.25rem;
    font-size: 1.05rem;
    color: var(--text);
    background: var(--surface-muted);
    border: 2px solid var(--border);
    border-radius: var(--radius);
}
.btn[aria-pressed='true'] {
    color: var(--on-accent);
    background: var(--accent);
    border-color: var(--accent);
}
.btn.primary {
    flex: 1;
    min-height: 3.5rem;
    color: var(--on-accent);
    background: var(--accent);
    border-color: var(--accent);
}
.btn:disabled {
    opacity: 0.5;
}
</style>
