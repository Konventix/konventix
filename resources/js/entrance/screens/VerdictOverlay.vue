<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { OwedCheck } from '../lib/checks';
import { t } from '../lib/i18n';
import type { Verdict } from '../lib/verdict';
import { createOverlayKeyBuffer } from '../lib/wedge';

/**
 * The full-screen answer for one scan (entrance PWA design §6.3). Icon and
 * word always, never colour alone; the word is sized to read from two
 * metres. No name anywhere (ADR-0033): the only identity is the reference.
 *
 * Green closes itself after three seconds, yellow waits until every owed
 * check is answered and then for "Continue", red closes on a tap only. The
 * section is the click target for green and red (a tap anywhere, padding
 * included); the red button's own click bubbles up to it, so `close` fires
 * once.
 *
 * A hardware scanner keeps working while the overlay is up: its keystrokes
 * are collected here (`createOverlayKeyBuffer`) and the finished code goes
 * up as `code`, the app decides what it means (green closes and processes it,
 * yellow and red ignore it). The scanner's Enter is swallowed so it can never
 * click a focused button; focus therefore sits on the section, not a button.
 * An operator without a scanner tabs to the buttons and uses Space or Enter
 * as usual: their keys are too slow and too few to form a code.
 */
const props = defineProps<{
    verdict: Verdict;
    answers: Record<string, 'confirmed' | 'refused'>;
}>();

const emit = defineEmits<{
    answer: [key: string, outcome: 'confirmed' | 'refused'];
    continue: [];
    close: [];
    code: [code: string];
}>();

const AUTO_CLOSE_MS = 3000;
const root = ref<HTMLElement | null>(null);
let timer: number | undefined;
let previouslyFocused: HTMLElement | null = null;
const keys = createOverlayKeyBuffer();

const allAnswered = computed(() =>
    props.verdict.checks.every(
        (check) => props.answers[check.key] !== undefined,
    ),
);

/** An event-wide check reads differently from the ticket's own document check. */
function checkHeadline(check: OwedCheck): string {
    return check.source === 'event'
        ? t('Event check — :label', { label: check.label })
        : t('Document check — :label', { label: check.label });
}

function arm(): void {
    window.clearTimeout(timer);

    if (props.verdict.kind === 'green') {
        timer = window.setTimeout(() => emit('close'), AUTO_CLOSE_MS);
    }
}

/** Capture phase on the document: it sees the scanner wherever focus is, before a button can act on Enter. */
function onKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }

    const { consumed, code } = keys.push(event.key, event.timeStamp);

    if (consumed) {
        event.preventDefault();
        event.stopPropagation();
    }

    if (code !== null) {
        emit('code', code);
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    arm();
    // The section, never a button: a scanner's Enter must not click one. The
    // screen reader reads the alertdialog; keyboard users Tab to the buttons.
    root.value?.focus();
});
// A new scan replaces the verdict object; restart the clock for it.
watch(() => props.verdict, arm);
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown, true);
    window.clearTimeout(timer);
    previouslyFocused?.focus();
});
</script>

<template>
    <section
        ref="root"
        :class="['verdict', verdict.kind]"
        role="alertdialog"
        aria-modal="true"
        :aria-live="verdict.kind === 'red' ? 'assertive' : 'polite'"
        :aria-label="verdict.word"
        tabindex="-1"
        @click="verdict.kind === 'yellow' ? undefined : emit('close')"
        @keydown.esc="verdict.kind === 'yellow' ? undefined : emit('close')"
    >
        <component
            :is="verdict.kind === 'red' ? 'button' : 'div'"
            :type="verdict.kind === 'red' ? 'button' : undefined"
            :class="['body', { 'tap-close': verdict.kind === 'red' }]"
        >
            <svg
                class="icon"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="3"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path v-if="verdict.kind === 'green'" d="M4 12.5l5 5L20 6.5" />
                <template v-else-if="verdict.kind === 'yellow'">
                    <path d="M12 3L2 20.5h20z" />
                    <path d="M12 10v5" />
                    <path d="M12 18.2v.1" />
                </template>
                <path v-else d="M5 5l14 14M19 5L5 19" />
            </svg>

            <p class="word">{{ verdict.word }}</p>

            <p v-if="verdict.reference" class="reference">
                {{ $t('Ticket :reference', { reference: verdict.reference }) }}
            </p>
            <p v-if="verdict.ticketType" class="ticket-type">
                {{ verdict.ticketType }}
            </p>
            <p
                v-if="verdict.handout"
                class="handout"
                data-test="verdict-handout"
            >
                {{ verdict.handout }}
            </p>
            <p v-if="verdict.reason" class="reason">{{ verdict.reason }}</p>
            <p v-if="verdict.kind === 'red'" class="hint">
                {{ $t('Tap to close') }}
            </p>
        </component>

        <div v-if="verdict.kind === 'yellow'" class="checks">
            <div
                v-for="check in verdict.checks"
                :key="check.key"
                class="check"
                role="group"
                :aria-label="checkHeadline(check)"
            >
                <p class="check-label">
                    {{ checkHeadline(check) }}
                </p>
                <p v-if="check.hint" class="check-hint">
                    {{ check.hint }}
                </p>
                <div class="answer-row">
                    <button
                        type="button"
                        class="answer"
                        :aria-pressed="answers[check.key] === 'confirmed'"
                        @click="emit('answer', check.key, 'confirmed')"
                    >
                        {{ $t('Confirmed') }}
                    </button>
                    <button
                        type="button"
                        class="answer"
                        :aria-pressed="answers[check.key] === 'refused'"
                        @click="emit('answer', check.key, 'refused')"
                    >
                        {{ $t('Refused') }}
                    </button>
                </div>
            </div>
            <button
                type="button"
                class="continue"
                :disabled="!allAnswered"
                @click="emit('continue')"
            >
                {{ $t('Continue') }}
            </button>
        </div>
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008); each verdict colour pairs with its own
   -contrast text colour, which holds in light and dark mode. */
.verdict {
    position: fixed;
    inset: 0;
    display: grid;
    place-items: center;
    align-content: center;
    gap: 1rem;
    text-align: center;
    padding: 1.5rem;
    z-index: 10;
    overflow-y: auto;
    outline: none;
}
.green {
    background: var(--success);
    color: var(--success-contrast);
}
.yellow {
    background: var(--warning);
    color: var(--warning-contrast);
}
.red {
    background: var(--danger);
    color: var(--danger-contrast);
}
.body {
    display: grid;
    justify-items: center;
    gap: 0.5rem;
    width: 100%;
    margin: 0;
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
}
.tap-close {
    min-height: 100%;
    align-content: center;
    cursor: pointer;
}
.body p {
    margin: 0;
}
.icon {
    width: clamp(6rem, 28vw, 10rem);
    height: clamp(6rem, 28vw, 10rem);
}
.word {
    font-size: clamp(3rem, 14vw, 6rem);
    font-weight: 800;
    letter-spacing: 0.04em;
    line-height: 1.05;
}
.handout {
    font-size: 1.6rem;
    font-weight: 700;
    max-width: 40rem;
}
.reason {
    font-size: 1.6rem;
    max-width: 40rem;
}
.reference {
    font-family: var(--font-mono, monospace);
    font-size: 1.4rem;
}
.ticket-type {
    font-size: 1.2rem;
}
.hint {
    margin-top: 1rem;
    font-size: 1.1rem;
    text-decoration: underline;
}
.checks {
    display: grid;
    gap: 1rem;
    width: 100%;
    max-width: 32rem;
}
.check {
    display: grid;
    gap: 0.5rem;
    padding: 1rem;
    border: 2px solid currentColor;
    border-radius: var(--radius);
    text-align: left;
}
.check p {
    margin: 0;
}
.check-label {
    font-size: 1.3rem;
    font-weight: 700;
}
.check-hint {
    font-size: 1.1rem;
}
.answer-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.75rem;
}
.answer,
.continue {
    padding: 0.9rem;
    font-size: 1.2rem;
    font-weight: 700;
    border-radius: var(--radius);
    border: 2px solid currentColor;
    background: transparent;
    color: inherit;
    cursor: pointer;
}
/* A pressed answer inverts, so the state is not carried by colour alone. */
.answer[aria-pressed='true'] {
    background: var(--warning-contrast);
    color: var(--warning);
}
.continue {
    background: var(--warning-contrast);
    color: var(--warning);
}
.continue:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
:is(button):focus-visible {
    outline: 4px solid currentColor;
    outline-offset: 4px;
}
</style>
