<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { CameraOption } from '../lib/camera';

/**
 * The camera picker (entrance PWA, 0.15.2): one entry per video input, the
 * one in use marked, Cancel. Focus lands on the current camera (or Cancel) and
 * Tab stays inside, like the reset dialog.
 */
const props = defineProps<{
    cameras: CameraOption[];
    /** The deviceId in use, when the browser reports it. */
    current: string | null;
}>();

const emit = defineEmits<{
    choose: [deviceId: string];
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

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('close');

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

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    (
        root.value?.querySelector<HTMLElement>('[aria-current="true"]') ??
        root.value?.querySelector<HTMLElement>('[data-test="camera-cancel"]')
    )?.focus();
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
        aria-labelledby="camera-title"
        data-test="camera-sheet"
    >
        <h1 id="camera-title">{{ $t('Camera') }}</h1>

        <div class="choices">
            <button
                v-for="camera in props.cameras"
                :key="camera.deviceId"
                type="button"
                class="btn"
                data-test="camera-option"
                :aria-current="camera.deviceId === current ? 'true' : undefined"
                @click="emit('choose', camera.deviceId)"
            >
                {{ camera.label }}
                <span v-if="camera.deviceId === current">
                    ({{ $t('in use') }})
                </span>
            </button>
            <button
                type="button"
                class="btn"
                data-test="camera-cancel"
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
.choices {
    display: grid;
    gap: 0.75rem;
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
.btn[aria-current='true'] {
    border-color: var(--accent);
    box-shadow: inset 0 0 0 2px var(--accent);
}
.btn:focus-visible {
    outline: 3px solid var(--text);
    outline-offset: 3px;
}
</style>
