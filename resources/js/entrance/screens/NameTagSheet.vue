<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { crewTag, filterCrew, freeTextTag } from '../lib/nameTag';
import type { CrewMember, NameTag } from '../lib/nameTag';
import { createOverlayKeyBuffer } from '../lib/wedge';

/**
 * Who is at the door (spec §6.2, D-ENT-02): a name tag for the audit trail,
 * not a login. Step one is a tap on a crew member (or "someone else" and a
 * typed name); nothing applies until step two, Confirm. Shown once after
 * pairing as a required screen, and again from the top bar to change hands.
 * The crew list is the one personal datum a device holds (ADR-0033
 * amendment), and it stays on this screen.
 *
 * A hardware scanner can still be read while this sheet is up (the camera
 * too, but `onCode` ignores both). Its keystrokes must not end up in the
 * filter or name field: the same burst detector the verdict overlay uses
 * recognises a scanned code by its rhythm, and when its Enter arrives the
 * field is put back as it was before the burst.
 */
const props = defineProps<{
    crew: CrewMember[];
    current: NameTag | null;
    required: boolean;
}>();

const emit = defineEmits<{
    confirm: [tag: NameTag];
    close: [];
}>();

const query = ref('');
const someoneElse = ref(false);
const typed = ref('');
const selected = ref<NameTag | null>(null);
const filter = ref<HTMLInputElement | null>(null);

const visible = computed(() => filterCrew(props.crew, query.value));

function pick(member: CrewMember): void {
    someoneElse.value = false;
    selected.value = crewTag(member);
}

function chooseSomeoneElse(): void {
    someoneElse.value = true;
    selected.value = freeTextTag(typed.value);
}

// A watch, not an @input handler: the order of v-model's listener and a
// second one is not something to lean on.
watch(typed, () => {
    if (someoneElse.value) {
        selected.value = freeTextTag(typed.value);
    }
});

function isPicked(member: CrewMember): boolean {
    return selected.value?.user_id === member.user_id;
}

function confirm(): void {
    if (selected.value !== null) {
        emit('confirm', selected.value);
    }
}

const keys = createOverlayKeyBuffer();
const BURST_GAP_MS = 100;
let lastKeyAt = 0;
let before = { query: '', typed: '' };
let previouslyFocused: HTMLElement | null = null;

/** Capture phase on the document, like the overlay: it sees the scanner before the field does. */
function onKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }

    // The first key of a possible burst: remember the fields as they were.
    if (event.key.length === 1 && event.timeStamp - lastKeyAt > BURST_GAP_MS) {
        before = { query: query.value, typed: typed.value };
    }

    if (event.key.length === 1) {
        lastKeyAt = event.timeStamp;
    }

    const { consumed } = keys.push(event.key, event.timeStamp);

    if (consumed) {
        event.preventDefault();
        event.stopPropagation();
        query.value = before.query;
        typed.value = before.typed;
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    previouslyFocused =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    filter.value?.focus();
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown, true);
    previouslyFocused?.focus();
});
</script>

<template>
    <section
        class="sheet"
        role="dialog"
        aria-modal="true"
        :aria-label="$t('Name tag')"
        @keydown.esc="required ? undefined : emit('close')"
    >
        <header class="head">
            <h1>{{ $t('Who is at the door?') }}</h1>
            <p v-if="current !== null" class="muted">
                {{ $t('Now: :name', { name: current.label }) }}
            </p>
            <p class="muted">
                {{
                    $t(
                        'Your name goes on every scan and search you make from this device. It is not a login.',
                    )
                }}
            </p>
        </header>

        <input
            ref="filter"
            v-model="query"
            class="field"
            type="search"
            autocomplete="off"
            :aria-label="$t('Filter crew')"
            :placeholder="$t('Filter crew')"
        />

        <ul class="list">
            <li v-for="member in visible" :key="member.user_id">
                <button
                    type="button"
                    class="row"
                    :aria-pressed="isPicked(member)"
                    @click="pick(member)"
                >
                    {{ member.display_name }}
                </button>
            </li>
            <li v-if="visible.length === 0" class="muted empty">
                {{ $t('Nobody on the crew list matches.') }}
            </li>
        </ul>

        <button
            type="button"
            class="row else"
            :aria-pressed="someoneElse"
            @click="chooseSomeoneElse"
        >
            {{ $t('Someone else') }}
        </button>
        <input
            v-if="someoneElse"
            v-model="typed"
            class="field"
            autocomplete="off"
            :aria-label="$t('Type a name')"
            :placeholder="$t('Type a name')"
        />

        <footer class="foot">
            <p v-if="selected !== null" class="chosen">
                {{ $t('Name tag: :name', { name: selected.label }) }}
            </p>
            <button
                type="button"
                class="btn primary"
                :disabled="selected === null"
                @click="confirm"
            >
                {{ $t('Confirm') }}
            </button>
            <button
                v-if="!required"
                type="button"
                class="btn"
                @click="emit('close')"
            >
                {{ $t('Cancel') }}
            </button>
        </footer>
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
.head h1 {
    margin: 0 0 0.25rem;
    font-size: 1.5rem;
}
.muted {
    margin: 0.25rem 0 0;
    color: var(--text-muted);
    font-size: 0.9rem;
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
.row {
    width: 100%;
    min-height: 3.5rem;
    padding: 0.75rem 1rem;
    font-size: 1.15rem;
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
.empty {
    padding: 0.75rem 0;
}
.foot {
    position: sticky;
    bottom: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 0.75rem;
    align-items: center;
    margin-top: auto;
    padding: 0.75rem 0;
    background: var(--surface);
}
.chosen {
    flex: 1 1 100%;
    margin: 0;
    font-weight: 600;
}
.btn {
    min-height: 3.5rem;
    padding: 0 1.5rem;
    font-size: 1.1rem;
    color: var(--text);
    background: var(--surface-muted);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.btn.primary {
    flex: 1;
    color: var(--on-accent);
    background: var(--accent);
    border-color: var(--accent);
}
.btn:disabled {
    opacity: 0.5;
}
</style>
