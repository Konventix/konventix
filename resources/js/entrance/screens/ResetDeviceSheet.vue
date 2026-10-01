<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * The "Reset device" confirmation (entrance PWA, patch 0.15.1): three
 * choices, the first of which also revokes this device's token on the server.
 * Unsynced scans are named before the choices (the reset deletes them) with a
 * "Sync now" to save them first; the reset itself is never blocked.
 */
const props = defineProps<{
    /** Scans on this device the server has not acknowledged yet. */
    unsynced: number;
    syncing: boolean;
    /** A reset is running: every button rests. */
    busy: boolean;
    /** The server could not be reached when revoking: only local reset or cancel remain. */
    unreachable: boolean;
}>();

const emit = defineEmits<{
    sync: [];
    revoke: [];
    local: [];
    close: [];
}>();

const root = ref<HTMLElement | null>(null);
let previouslyFocused: HTMLElement | null = null;

function focusables(): HTMLElement[] {
    return Array.from(
        root.value?.querySelectorAll<HTMLElement>('button:not([disabled])') ??
            [],
    );
}

/** Tab stays inside the dialog (WCAG 2.4.3): the scanner behind it is not reachable. */
function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();

        if (!props.busy) {
            emit('close');
        }

        return;
    }

    if (event.key !== 'Tab') {
        return;
    }

    const items = focusables();

    if (items.length === 0) {
        event.preventDefault();

        return;
    }

    const first = items[0];
    const last = items[items.length - 1];
    const active = document.activeElement;

    if (event.shiftKey && (active === first || !root.value?.contains(active))) {
        event.preventDefault();
        last.focus();
    } else if (
        !event.shiftKey &&
        (active === last || !root.value?.contains(active))
    ) {
        event.preventDefault();
        first.focus();
    }
}

function focusCancel(): void {
    root.value
        ?.querySelector<HTMLElement>('[data-test="reset-cancel"]')
        ?.focus();
}

/** Set by the revoke button, so only it says "Revoking…" while the request runs. */
const revoking = ref(false);

watch(
    () => props.busy,
    (busy) => {
        if (!busy) {
            revoking.value = false;
        }
    },
);

function onRevoke(): void {
    revoking.value = true;
    emit('revoke');
}

// A disabled button drops focus to the body: put it back on the safe choice
// when the buttons rest, and when the choices change after a failure.
watch(
    () => [props.busy, props.unreachable],
    () => void nextTick(focusCancel),
);

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    // Cancel first: the safe choice is where focus lands.
    focusCancel();
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown, true);
    previouslyFocused?.focus();
});
</script>

<template>
    <section
        ref="root"
        class="sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reset-title"
        aria-describedby="reset-explain"
        data-test="reset-sheet"
    >
        <h1 id="reset-title">{{ $t('Reset device') }}</h1>
        <p id="reset-explain" class="explain">
            {{
                $t(
                    'A reset removes the pairing and everything stored on this device. To use it again you need a new pairing link.',
                )
            }}
        </p>

        <div
            v-if="unsynced > 0"
            class="warning"
            role="alert"
            data-test="reset-unsynced"
        >
            <p>
                {{
                    $t(
                        'Scans not synced yet: :count. A reset deletes them for good.',
                        { count: String(unsynced) },
                    )
                }}
            </p>
            <button
                type="button"
                class="btn"
                data-test="reset-sync"
                :disabled="busy || syncing"
                @click="emit('sync')"
            >
                {{ syncing ? $t('Syncing…') : $t('Sync now') }}
            </button>
        </div>

        <p
            v-if="unreachable"
            class="warning"
            role="alert"
            data-test="reset-unreachable"
        >
            {{
                $t(
                    'The server could not be reached, so the token was not revoked. You can reset this device only and revoke its pairing in the console later.',
                )
            }}
        </p>

        <div class="choices">
            <template v-if="!unreachable">
                <button
                    type="button"
                    class="btn danger"
                    data-test="reset-revoke"
                    :disabled="busy"
                    @click="onRevoke"
                >
                    {{
                        revoking
                            ? $t('Revoking…')
                            : $t('Revoke on server and reset')
                    }}
                </button>
                <p class="hint">
                    {{
                        $t(
                            'The pairing is cancelled on the server too, so nobody can use this device’s token any more.',
                        )
                    }}
                </p>
            </template>
            <button
                type="button"
                class="btn danger"
                data-test="reset-local"
                :disabled="busy"
                @click="emit('local')"
            >
                {{ $t('Reset this device only') }}
            </button>
            <p class="hint">
                {{
                    $t(
                        'The pairing stays valid on the server. You can revoke it in the console.',
                    )
                }}
            </p>
            <button
                type="button"
                class="btn"
                data-test="reset-cancel"
                :disabled="busy"
                @click="emit('close')"
            >
                {{ $t('Cancel') }}
            </button>
        </div>
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008). */
.sheet {
    position: fixed;
    inset: 0;
    z-index: 10;
    overflow-y: auto;
    padding: 1.25rem;
    background: var(--surface);
    color: var(--text);
}
.sheet > * {
    max-width: 40rem;
    margin-left: auto;
    margin-right: auto;
}
.explain,
.hint {
    color: var(--text-muted);
}
.hint {
    margin: 0.3rem auto 0.9rem;
}
.warning {
    margin-top: 1rem;
    padding: 0.75rem 1rem;
    border: 2px solid var(--warning);
    border-radius: var(--radius);
}
.warning p {
    margin: 0 0 0.6rem;
}
.warning > p:last-child {
    margin-bottom: 0;
}
.choices {
    display: grid;
    margin-top: 1.25rem;
}
.btn {
    display: block;
    width: 100%;
    min-height: 3rem;
    padding: 0.85rem;
    font: inherit;
    font-weight: 600;
    border: 2px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    cursor: pointer;
}
.btn.danger {
    border-color: var(--danger);
    background: var(--danger);
    color: var(--danger-contrast);
}
.btn:disabled {
    opacity: 0.6;
    cursor: default;
}
.btn:focus-visible {
    outline: 3px solid var(--text);
    outline-offset: 3px;
}
</style>
