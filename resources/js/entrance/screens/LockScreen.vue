<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { PIN_MAX_DIGITS, PIN_MIN_DIGITS } from '../lib/doorLock';
import { createFieldBurstGuard } from '../lib/wedge';

/**
 * The door's PIN lock screen (#657, D-LCK-01): a full-screen dialog that
 * covers the scan screen until the right PIN is entered. A numeric pad for
 * fingers and the number keys for a keyboard; a hardware scanner's burst of
 * keys is thrown away instead of being read as a PIN (D-LCK-08).
 *
 * It only emits the digits; the parent checks them against the lock. The PIN
 * is checked on this device (offline), so this is a barrier against accidents
 * and casual misuse, not strong security, and the text does not claim more.
 */
const props = defineProps<{
    /** A check is running (key derivation takes a moment on an old tablet). */
    busy: boolean;
    /** Seconds left of the wait after too many wrong tries; 0 = none. */
    waitSeconds: number;
    /** The last try was wrong. */
    wrong: boolean;
}>();

const emit = defineEmits<{
    submit: [pin: string];
}>();

const root = ref<HTMLElement | null>(null);
const entered = ref('');
const burst = createFieldBurstGuard<string>();

const waiting = computed(() => props.waitSeconds > 0);
const canSubmit = computed(
    () =>
        !props.busy && !waiting.value && entered.value.length >= PIN_MIN_DIGITS,
);
const padKeys = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

function addDigit(digit: string): void {
    if (props.busy || waiting.value) {
        return;
    }

    if (entered.value.length < PIN_MAX_DIGITS) {
        entered.value += digit;
    }
}

function removeDigit(): void {
    entered.value = entered.value.slice(0, -1);
}

function submit(): void {
    if (!canSubmit.value) {
        return;
    }

    const pin = entered.value;

    // Gone from the screen at once, whatever the answer is.
    entered.value = '';
    emit('submit', pin);
}

function focusables(): HTMLElement[] {
    return Array.from(
        root.value?.querySelectorAll<HTMLElement>('button:not([disabled])') ??
            [],
    );
}

/**
 * Document-level and capturing, like the other dialogs: nothing typed while
 * the door is locked may reach the scan screen behind it.
 */
function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Tab') {
        const items = focusables();
        const active = document.activeElement;

        if (items.length === 0) {
            event.preventDefault();
            root.value?.focus();

            return;
        }

        const first = items[0];
        const last = items[items.length - 1];

        if (
            event.shiftKey &&
            (active === first ||
                active === root.value ||
                !root.value?.contains(active))
        ) {
            event.preventDefault();
            last.focus();
        } else if (
            !event.shiftKey &&
            (active === last || !root.value?.contains(active))
        ) {
            event.preventDefault();
            first.focus();
        }

        return;
    }

    const onButton =
        event.target instanceof HTMLButtonElement &&
        event.target !== root.value;

    // Enter and Space on a focused pad button press that button.
    if ((event.key === 'Enter' || event.key === ' ') && onButton) {
        return;
    }

    const { consumed, restore } = burst.push(
        event.key,
        event.timeStamp,
        entered.value,
    );

    event.preventDefault();
    event.stopPropagation();

    if (consumed) {
        // A scanner typed a code and pressed Enter: not a PIN, not a try.
        entered.value = restore ?? '';

        return;
    }

    if (/^[0-9]$/.test(event.key)) {
        addDigit(event.key);
    } else if (event.key === 'Backspace') {
        removeDigit();
    } else if (event.key === 'Enter') {
        submit();
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    root.value?.focus();
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown, true);
});

// A wrong try or a wait starts from an empty entry; focus stays in the dialog.
watch(
    () => [props.wrong, props.waitSeconds > 0],
    () => {
        entered.value = '';
    },
);
</script>

<template>
    <section
        ref="root"
        class="lock"
        role="dialog"
        aria-modal="true"
        aria-labelledby="lock-title"
        aria-describedby="lock-explain"
        tabindex="-1"
        data-test="lock-screen"
    >
        <h1 id="lock-title">{{ $t('Door locked') }}</h1>
        <p id="lock-explain" class="explain">
            {{ $t('Enter the PIN to use the door again.') }}
        </p>

        <div
            class="entry"
            role="status"
            :aria-label="
                $t(':count digits entered', {
                    count: String(entered.length),
                })
            "
            data-test="lock-entry"
        >
            <span
                v-for="n in PIN_MAX_DIGITS"
                :key="n"
                :class="['dot', { filled: n <= entered.length }]"
                aria-hidden="true"
            />
        </div>

        <p v-if="waiting" class="notice" role="alert" data-test="lock-wait">
            {{
                $t('Too many wrong tries. Try again in :seconds seconds.', {
                    seconds: String(waitSeconds),
                })
            }}
        </p>
        <p v-else-if="wrong" class="notice" role="alert" data-test="lock-wrong">
            {{ $t('Wrong PIN. Try again.') }}
        </p>
        <p v-else-if="busy" class="notice" role="status">
            {{ $t('Checking…') }}
        </p>

        <div class="pad" role="group" :aria-label="$t('PIN pad')">
            <button
                v-for="key in padKeys"
                :key="key"
                type="button"
                class="key"
                :disabled="busy || waiting"
                :data-test="`lock-key-${key}`"
                @mousedown.prevent
                @click="addDigit(key)"
            >
                {{ key }}
            </button>
            <button
                type="button"
                class="key"
                :disabled="busy || entered.length === 0"
                :aria-label="$t('Delete last digit')"
                data-test="lock-delete"
                @mousedown.prevent
                @click="removeDigit"
            >
                {{ '⌫' }}
            </button>
            <button
                type="button"
                class="key"
                :disabled="busy || waiting"
                data-test="lock-key-0"
                @mousedown.prevent
                @click="addDigit('0')"
            >
                {{ '0' }}
            </button>
            <button
                type="button"
                class="key ok"
                :disabled="!canSubmit"
                data-test="lock-submit"
                @mousedown.prevent
                @click="submit"
            >
                {{ $t('Unlock door') }}
            </button>
        </div>

        <p class="hint">
            {{
                $t(
                    'Forgotten the PIN? An organizer can change or remove it in the console. This door picks that up the next time it syncs.',
                )
            }}
        </p>
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008). Above every other sheet (z-index 10). */
.lock {
    position: fixed;
    inset: 0;
    z-index: 100;
    display: flex;
    flex-direction: column;
    align-items: center;
    overflow-y: auto;
    padding: 1.25rem;
    background: var(--surface);
    color: var(--text);
}
.lock:focus {
    outline: none;
}
.explain,
.hint {
    max-width: 28rem;
    margin: 0.25rem 0 1rem;
    text-align: center;
    color: var(--text-muted);
}
.hint {
    margin-top: 1.25rem;
    font-size: 0.95rem;
}
h1 {
    margin: 1rem 0 0;
}
.entry {
    display: flex;
    gap: 0.6rem;
    min-height: 1.5rem;
    margin-bottom: 0.75rem;
}
.dot {
    width: 1.1rem;
    height: 1.1rem;
    border: 2px solid var(--border);
    border-radius: 999px;
}
.dot.filled {
    background: var(--text);
    border-color: var(--text);
}
.notice {
    margin: 0 0 0.75rem;
    padding: 0.5rem 1rem;
    border: 2px solid var(--danger);
    border-radius: var(--radius);
    font-weight: 600;
    text-align: center;
}
.pad {
    display: grid;
    grid-template-columns: repeat(3, minmax(4.5rem, 6rem));
    gap: 0.75rem;
}
.key {
    min-height: 4.5rem;
    border: 2px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface-muted);
    color: var(--text);
    font: inherit;
    font-size: 1.75rem;
    font-weight: 700;
    cursor: pointer;
    touch-action: manipulation;
}
.key.ok {
    border-color: var(--accent);
    background: var(--accent);
    color: var(--on-accent);
    font-size: 1.15rem;
}
.key:disabled {
    opacity: 0.5;
    cursor: default;
}
.key:focus-visible {
    outline: 4px solid var(--text);
    outline-offset: 2px;
}
</style>
