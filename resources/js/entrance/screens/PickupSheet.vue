<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { t } from '../lib/i18n';
import {
    clampQuantity,
    codeToLookUp,
    handOverLines,
    isCompleteCode,
    lineSummary,
    nextQuantities,
    pickupFailure,
    refusalSentence,
    requiredAge,
    ticketHint,
    unitsChosen,
} from '../lib/pickup';
import type { PickupLine, PickupView, Quantities } from '../lib/pickup';
import { latestWins, shouldCloseOnEscape } from '../lib/search';
import { DeviceRejectedError, EntranceApiError } from '../lib/sync';
import type { EntranceApi, OperatorTag } from '../lib/sync';
import type { PickupScan } from '../lib/useScanPipeline';

/**
 * The door's pickup mode (ADR-0087 point 6, D-COM-23, D-COM-24, D-COM-33):
 * scan or type the pickup code, see the lines and what is left of each,
 * choose how many go out now (the rest stays), confirm the collector's age
 * where a line is marked 16 or 18, hand over, see the result. Online only:
 * every step is a request, and offline the sheet says so and does nothing.
 *
 * **The order lives in this component's refs and nowhere else.** It names
 * the buyer (a hint, never a gate: whoever shows the code collects), so —
 * like the search sheet — nothing here imports a store writer, and the order
 * is dropped on unmount, when the page is hidden and when the next guest is
 * served (`pickupSheet.guard.test.ts`).
 */
const props = defineProps<{
    api: EntranceApi;
    online: boolean;
    operator: OperatorTag;
    /** A pickup QR scanned while the sheet is up (or the one that opened it). */
    scanned: PickupScan | null;
    /** Something sits above the sheet (the name tag sheet): Escape is not ours. */
    covered: boolean;
}>();

const emit = defineEmits<{
    close: [];
    deviceRejected: [token: string];
}>();

type Status = 'idle' | 'looking' | 'sending';

const code = ref('');
const view = ref<PickupView | null>(null);
const quantities = ref<Quantities>({});
const ageConfirmed = ref(false);
const status = ref<Status>('idle');
/** The last refusal or failure, as a sentence; cleared by the next step. */
const problem = ref<string | null>(null);
/** The last handover that went through, as a sentence. */
const success = ref<string | null>(null);
const field = ref<HTMLInputElement | null>(null);
const root = ref<HTMLElement | null>(null);

const guard = latestWins();
let controller: AbortController | null = null;
let previouslyFocused: HTMLElement | null = null;

const lines = computed<PickupLine[]>(() => view.value?.lines ?? []);
const age = computed(() => requiredAge(lines.value, quantities.value));
const chosen = computed(() => unitsChosen(quantities.value));
const canLookUp = computed(
    () =>
        props.online &&
        status.value === 'idle' &&
        isCompleteCode(codeToLookUp(code.value)),
);
const canHandOver = computed(
    () =>
        props.online &&
        view.value !== null &&
        view.value.open &&
        status.value === 'idle' &&
        chosen.value > 0 &&
        (age.value === null || ageConfirmed.value),
);

// A confirmation given for 18 does not stand once the 18 line is taken out.
watch(age, (now) => {
    if (now === null) {
        ageConfirmed.value = false;
    }
});

function show(order: PickupView | null): void {
    view.value = order;
    quantities.value =
        order === null ? {} : nextQuantities(quantities.value, order.lines);
}

/** Everything this sheet knows about a guest, gone. */
function clearOrder(): void {
    controller?.abort();
    guard.begin();
    view.value = null;
    quantities.value = {};
    ageConfirmed.value = false;
    problem.value = null;
    success.value = null;
    status.value = 'idle';
}

function failed(error: unknown): void {
    if (error instanceof DeviceRejectedError) {
        emit('deviceRejected', error.token);

        return;
    }

    problem.value = pickupFailure(
        error instanceof EntranceApiError ? error.status : null,
    );
}

async function lookUp(): Promise<void> {
    if (!canLookUp.value) {
        return;
    }

    const typed = codeToLookUp(code.value);

    code.value = typed;

    clearOrder();

    const isCurrent = guard.begin();

    controller = new AbortController();
    status.value = 'looking';

    try {
        const order = await props.api.lookupPickup(
            typed,
            props.operator,
            controller.signal,
        );

        if (isCurrent()) {
            show(order);
        }
    } catch (error) {
        if (isCurrent()) {
            failed(error);
        }
    } finally {
        if (isCurrent()) {
            status.value = 'idle';
        }
    }
}

async function handOver(): Promise<void> {
    const order = view.value;

    if (order === null || !canHandOver.value) {
        return;
    }

    status.value = 'sending';
    problem.value = null;
    success.value = null;

    try {
        const result = await props.api.handOverPickup({
            ...props.operator,
            code: order.pickupCode,
            lines: handOverLines(quantities.value, order.lines),
            age_confirmed: age.value !== null && ageConfirmed.value,
        });

        // The order as it now stands, on a refusal too: a stale view is
        // replaced by the truth, never resent as it was.
        if (result.order !== null) {
            show(result.order);
        }

        if (result.handedOver) {
            ageConfirmed.value = false;
            success.value = t(':count handed over.', {
                count: String(result.units),
            });
        } else {
            problem.value = refusalSentence(result.refusal, result.message);
        }
    } catch (error) {
        failed(error);
    } finally {
        status.value = 'idle';
    }
}

/** The next guest: the code field, empty, and nothing of this order left. */
function next(): void {
    clearOrder();
    code.value = '';
    void nextTick(() => field.value?.focus());
}

function setQuantity(lineId: string, value: number): void {
    const entry = quantities.value[lineId];

    if (entry === undefined) {
        return;
    }

    quantities.value = {
        ...quantities.value,
        [lineId]: { ...entry, quantity: clampQuantity(value, entry.left) },
    };
    problem.value = null;
    success.value = null;
}

function step(lineId: string, by: number): void {
    setQuantity(lineId, (quantities.value[lineId]?.quantity ?? 0) + by);
}

/** The mark in words, as the shop says it (D-COM-33). */
function ageLabel(minimumAge: number): string {
    return minimumAge >= 18 ? t('From 18 years') : t('From 16 years');
}

function onAgeConfirmed(event: Event): void {
    ageConfirmed.value = (event.target as HTMLInputElement).checked;
    problem.value = null;
}

// A pickup QR read by the camera while the sheet is up: look that one up.
watch(
    () => props.scanned,
    (scan) => {
        if (scan === null || status.value === 'sending') {
            return;
        }

        code.value = scan.code;
        void lookUp();
    },
    { immediate: true },
);

/** Document-level, so Escape closes the sheet wherever focus is inside it. */
function onEscape(event: KeyboardEvent): void {
    const dialog =
        event.target instanceof Element
            ? event.target.closest('[role="dialog"], [role="alertdialog"]')
            : null;

    if (
        shouldCloseOnEscape({
            key: event.key,
            defaultPrevented: event.defaultPrevented,
            covered: props.covered,
            insideOtherDialog: dialog !== null && dialog !== root.value,
        })
    ) {
        emit('close');
    }
}

function onVisibility(): void {
    if (document.visibilityState === 'hidden') {
        clearOrder();
        code.value = '';
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility);
    document.addEventListener('keydown', onEscape);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    field.value?.focus();
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibility);
    document.removeEventListener('keydown', onEscape);
    controller?.abort();

    // The buyer's name is for the screen only (ADR-0033, amended 2026-09-30).
    view.value = null;
    quantities.value = {};
    code.value = '';
    previouslyFocused?.focus();
});
</script>

<template>
    <section
        ref="root"
        class="sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="pickup-title"
        data-test="pickup-sheet"
    >
        <header class="head">
            <h1 id="pickup-title">{{ $t('Pickup') }}</h1>
            <button type="button" class="btn" @click="emit('close')">
                {{ $t('Close') }}
            </button>
        </header>

        <p v-if="!online" class="banner" role="status">
            {{
                $t(
                    'Pickups need a connection. Try again once the device is online.',
                )
            }}
        </p>

        <form class="find" novalidate @submit.prevent="lookUp">
            <label for="pickup-code" class="label">{{
                $t('Pickup code')
            }}</label>
            <div class="pair">
                <input
                    id="pickup-code"
                    ref="field"
                    v-model="code"
                    class="field"
                    type="text"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    enterkeyhint="search"
                    :placeholder="$t('Pickup code, e.g. ABCD-EFGH')"
                    :aria-describedby="
                        problem && view === null ? 'pickup-problem' : undefined
                    "
                    data-test="pickup-code"
                />
                <button
                    type="submit"
                    class="btn primary"
                    :disabled="!canLookUp"
                    data-test="pickup-look-up"
                >
                    {{ $t('Look up') }}
                </button>
            </div>
        </form>

        <p v-if="status === 'looking'" class="muted" role="status">
            {{ $t('Searching…') }}
        </p>

        <p
            v-if="problem !== null && view === null"
            id="pickup-problem"
            class="notice"
            role="alert"
            data-test="pickup-problem"
        >
            {{ problem }}
        </p>

        <template v-if="view !== null">
            <div class="identity" data-test="pickup-order">
                <strong class="code">{{ view.pickupCode }}</strong>
                <span class="muted">{{ view.orderReference }}</span>
                <span>{{ ticketHint(view) }}</span>
                <span class="muted">{{
                    $t(
                        'This is a hint only: whoever shows the code collects the goods.',
                    )
                }}</span>
            </div>

            <p
                v-if="!view.open"
                class="done"
                role="status"
                data-test="pickup-complete"
            >
                {{ $t('Everything in this order has been handed over.') }}
            </p>

            <ul class="list" data-test="pickup-lines">
                <li
                    v-for="line in view.lines"
                    :key="line.orderLineId"
                    class="line"
                    :data-test="`pickup-line-${line.orderLineId}`"
                >
                    <span class="what">
                        <strong>{{ line.label }}</strong>
                        <span
                            v-if="line.minimumAge !== null"
                            class="pill"
                            :title="ageLabel(line.minimumAge)"
                        >
                            <span aria-hidden="true"
                                >{{ line.minimumAge }}+</span
                            >
                            <span class="sr-only">{{
                                ageLabel(line.minimumAge)
                            }}</span>
                        </span>
                        <span v-if="line.prepared" class="pill">{{
                            $t('Prepared')
                        }}</span>
                    </span>
                    <span class="muted">{{ lineSummary(line) }}</span>
                    <span
                        v-if="line.leftQuantity > 0"
                        class="stepper"
                        role="group"
                        :aria-label="
                            $t('Hand over now: :item', { item: line.label })
                        "
                    >
                        <button
                            type="button"
                            class="btn"
                            :disabled="
                                status !== 'idle' ||
                                (quantities[line.orderLineId]?.quantity ??
                                    0) === 0
                            "
                            :aria-label="$t('One less')"
                            data-test="pickup-less"
                            @click="step(line.orderLineId, -1)"
                        >
                            −
                        </button>
                        <output
                            class="count"
                            :aria-label="
                                $t('Units to hand over: :item', {
                                    item: line.label,
                                })
                            "
                            data-test="pickup-quantity"
                            >{{
                                quantities[line.orderLineId]?.quantity ?? 0
                            }}</output
                        >
                        <button
                            type="button"
                            class="btn"
                            :disabled="
                                status !== 'idle' ||
                                (quantities[line.orderLineId]?.quantity ?? 0) >=
                                    line.leftQuantity
                            "
                            :aria-label="$t('One more')"
                            data-test="pickup-more"
                            @click="step(line.orderLineId, 1)"
                        >
                            +
                        </button>
                    </span>
                </li>
            </ul>

            <label
                v-if="view.open && age !== null"
                class="age"
                data-test="pickup-age"
            >
                <input
                    type="checkbox"
                    class="box"
                    :checked="ageConfirmed"
                    :disabled="status !== 'idle'"
                    @change="onAgeConfirmed"
                />
                <span>
                    <strong>{{
                        $t('Age check: :age years', { age: String(age) })
                    }}</strong>
                    <span class="block">{{
                        $t(
                            'I have checked the ID of the person collecting: they are at least :age years old.',
                            { age: String(age) },
                        )
                    }}</span>
                </span>
            </label>

            <p
                v-if="problem !== null"
                class="notice"
                role="alert"
                data-test="pickup-problem"
            >
                {{ problem }}
            </p>
            <p
                v-if="success !== null"
                class="done"
                role="status"
                data-test="pickup-success"
            >
                {{ success }}
            </p>

            <div class="pair">
                <button
                    v-if="view.open"
                    type="button"
                    class="btn primary"
                    :disabled="!canHandOver"
                    data-test="pickup-hand-over"
                    @click="handOver"
                >
                    {{
                        status === 'sending'
                            ? $t('Handing over…')
                            : $t('Hand over (:count)', {
                                  count: String(chosen),
                              })
                    }}
                </button>
                <button
                    type="button"
                    class="btn"
                    :disabled="status === 'sending'"
                    data-test="pickup-next"
                    @click="next"
                >
                    {{ $t('Next guest') }}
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
.find {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}
.label {
    font-weight: 600;
}
.muted {
    margin: 0;
    color: var(--text-muted);
    font-size: 0.9rem;
}
.banner,
.notice,
.done {
    margin: 0;
    padding: 0.6rem 0.9rem;
    font-weight: 600;
    background: var(--surface-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.notice {
    border-color: var(--danger);
}
.done {
    border-color: var(--accent);
}
.field {
    flex: 1;
    min-width: 0;
    padding: 0.85rem 1rem;
    font-size: 1.25rem;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--text);
    background: var(--surface-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.identity,
.line {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    padding: 0.75rem 1rem;
    background: var(--surface-raised);
    border: 2px solid var(--border);
    border-radius: var(--radius);
}
.code {
    font-family: var(--font-mono, monospace);
    font-size: 1.5rem;
    letter-spacing: 0.15em;
}
.list {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin: 0;
    padding: 0;
    list-style: none;
}
.what,
.pair,
.stepper {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}
.count {
    min-width: 3rem;
    text-align: center;
    font-size: 1.5rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}
.pill {
    padding: 0.15rem 0.6rem;
    font-size: 0.85rem;
    font-weight: 600;
    border: 1px solid var(--border);
    border-radius: 999px;
}
.age {
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    min-height: 3rem;
    padding: 0.75rem 1rem;
    background: var(--surface-raised);
    border: 2px solid var(--warning, var(--border));
    border-radius: var(--radius);
}
.box {
    width: 1.75rem;
    height: 1.75rem;
    flex-shrink: 0;
}
.block {
    display: block;
}
.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}
.btn {
    min-height: 3rem;
    min-width: 3rem;
    padding: 0 1.25rem;
    font-size: 1.05rem;
    color: var(--text);
    background: var(--surface-muted);
    border: 2px solid var(--border);
    border-radius: var(--radius);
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
