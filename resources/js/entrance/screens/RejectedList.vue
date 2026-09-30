<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { clockOf } from '../lib/clock';
import type { RejectedAfterSync } from '../lib/store';
import { reasonSentence } from '../lib/verdict';

/**
 * Scans the door admitted offline that the server refused after sync
 * (entrance PWA design section 6.6). The parent marks them seen when it opens
 * this sheet. Never a name (ADR-0033): a row is a reference, a reason and a
 * time on the device's own clock.
 */
const props = defineProps<{
    items: RejectedAfterSync[];
}>();

const emit = defineEmits<{
    close: [];
}>();

const closeButton = ref<HTMLButtonElement | null>(null);
let previouslyFocused: HTMLElement | null = null;

const newestFirst = computed(() =>
    [...props.items].sort(
        (a, b) => new Date(b.at).getTime() - new Date(a.at).getTime(),
    ),
);

onMounted(() => {
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    closeButton.value?.focus();
});
onBeforeUnmount(() => previouslyFocused?.focus());
</script>

<template>
    <section
        class="sheet"
        role="dialog"
        aria-modal="true"
        aria-labelledby="rejected-title"
        @keydown.esc="emit('close')"
        @keydown.tab.prevent="closeButton?.focus()"
    >
        <h1 id="rejected-title">{{ $t('Rejected afterwards') }}</h1>
        <p class="explain">
            {{
                $t(
                    'The door admitted these, but the server refused them after sync. Deal with the guest in person.',
                )
            }}
        </p>

        <p v-if="newestFirst.length === 0" class="empty">
            {{ $t('Nothing was rejected afterwards.') }}
        </p>
        <ul v-else class="rows">
            <li
                v-for="item in newestFirst"
                :key="item.client_scan_id"
                class="row"
            >
                <div class="line">
                    <span class="reference">{{
                        item.ticket_reference ?? $t('Unknown ticket')
                    }}</span>
                    <span v-if="!item.seen" class="new">{{ $t('New') }}</span>
                    <time class="time" :datetime="item.at">{{
                        clockOf(item.at)
                    }}</time>
                </div>
                <p class="reason">{{ reasonSentence(item.reason_code) }}</p>
            </li>
        </ul>

        <button
            ref="closeButton"
            type="button"
            class="close"
            @click="emit('close')"
        >
            {{ $t('Close') }}
        </button>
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
.explain {
    color: var(--text-muted);
}
.empty {
    margin-top: 1.5rem;
}
.rows {
    list-style: none;
    padding: 0;
    display: grid;
    gap: 0.75rem;
}
.row {
    padding: 0.75rem 1rem;
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.line {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}
.reference {
    font-family: var(--font-mono, monospace);
    font-weight: 700;
    font-size: 1.1rem;
}
.new {
    padding: 0.1rem 0.5rem;
    border-radius: var(--radius);
    background: var(--danger);
    color: var(--danger-contrast);
    font-size: 0.85rem;
    font-weight: 700;
}
.time {
    margin-left: auto;
    color: var(--text-muted);
}
.reason {
    margin: 0.4rem 0 0;
}
.close {
    display: block;
    width: 100%;
    margin-top: 1.25rem;
    padding: 0.85rem;
    font-size: 1rem;
    font-weight: 600;
    border: 0;
    border-radius: var(--radius);
    background: var(--accent);
    color: var(--on-accent);
}
.close:focus-visible {
    outline: 3px solid var(--text);
    outline-offset: 3px;
}
</style>
