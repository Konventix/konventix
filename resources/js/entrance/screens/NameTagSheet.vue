<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    crewTag,
    filterCrew,
    filterNames,
    freeTextTag,
    normalise,
} from '../lib/nameTag';
import type { CrewMember, NameTag } from '../lib/nameTag';
import { createFieldBurstGuard } from '../lib/wedge';

/**
 * Who is at the door (spec §6.2, D-ENT-02): a name tag for the audit trail,
 * not a login. Step one is a tap on a crew member (or "someone else" and a
 * typed name); nothing applies until step two, Confirm. Shown once after
 * pairing as a required screen, and again from the top bar to change hands.
 * The crew list and the names typed under "someone else" (#671, offered again
 * below the crew list) are the personal data a device holds (ADR-0033
 * amendment); both stay on this screen. A typed name is remembered only when
 * Confirm is pressed, and not when it was a scanner burst (`typedByScanner`).
 *
 * A hardware scanner can still be read while this sheet is up (the camera
 * too, but `onCode` ignores both). Its keystrokes must not end up in the
 * filter or name field: the same burst detector the verdict overlay uses
 * recognises a scanned code by its rhythm, and when its Enter arrives the
 * field is put back as it was before the burst.
 */
const props = defineProps<{
    crew: CrewMember[];
    /** Names typed before, latest use first; empty where the device has none. */
    savedNames?: string[];
    current: NameTag | null;
    required: boolean;
}>();

const emit = defineEmits<{
    /** `remember`: a free-text name may go on the device's list of typed names. */
    confirm: [tag: NameTag, remember: boolean];
    close: [];
    remove: [name: string];
}>();

const query = ref('');
const someoneElse = ref(false);
const typed = ref('');
const selected = ref<NameTag | null>(null);
const filter = ref<HTMLInputElement | null>(null);
const typedField = ref<HTMLInputElement | null>(null);
/**
 * Set when the typed field took a run of keys at scanner speed that no Enter
 * ended (a scanner without a terminator): `createFieldBurstGuard` only puts
 * the field back on an Enter, so without this a code could sit in the field
 * and be remembered as a name. Cleared when the field is put back or emptied.
 */
const typedByScanner = ref(false);

const visible = computed(() => filterCrew(props.crew, query.value));
const visibleNames = computed(() =>
    filterNames(props.savedNames ?? [], query.value),
);

function pickName(name: string): void {
    someoneElse.value = false;
    selected.value = freeTextTag(name);
}

function isNamePicked(name: string): boolean {
    const tag = selected.value;

    return (
        !someoneElse.value &&
        tag !== null &&
        tag.user_id === null &&
        normalise(tag.label) === normalise(name)
    );
}

/** Removing is not confirmed (a typo is the reason) and leaves the current name tag alone. */
function removeName(name: string): void {
    if (isNamePicked(name)) {
        selected.value = null;
    }

    emit('remove', name);
}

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
    if (typed.value === '') {
        typedByScanner.value = false;
    }

    if (someoneElse.value) {
        selected.value = freeTextTag(typed.value);
    }
});

function isPicked(member: CrewMember): boolean {
    return selected.value?.user_id === member.user_id;
}

function confirm(): void {
    if (selected.value !== null) {
        emit(
            'confirm',
            selected.value,
            selected.value.user_id === null &&
                !(someoneElse.value && typedByScanner.value),
        );
    }
}

// The guard's own defaults (wedge.ts): keys closer than this, this many in a row.
const BURST_GAP_MS = 100;
const BURST_MIN_KEYS = 6;
const burst = createFieldBurstGuard<{ query: string; typed: string }>();
let previouslyFocused: HTMLElement | null = null;
let runLength = 0;
let runAt = 0;

/** Capture phase on the document, like the overlay: it sees the scanner before the field does. */
function onKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }

    if (event.key.length === 1 && event.target === typedField.value) {
        runLength = event.timeStamp - runAt > BURST_GAP_MS ? 1 : runLength + 1;
        runAt = event.timeStamp;

        if (runLength >= BURST_MIN_KEYS) {
            typedByScanner.value = true;
        }
    }

    const { consumed, restore } = burst.push(event.key, event.timeStamp, {
        query: query.value,
        typed: typed.value,
    });

    if (consumed) {
        event.preventDefault();
        event.stopPropagation();

        if (restore !== null) {
            query.value = restore.query;
            typed.value = restore.typed;
            typedByScanner.value = false;
        }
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

        <template v-if="visibleNames.length > 0">
            <h2 class="sub">{{ $t('Names typed before') }}</h2>
            <ul class="list" data-test="saved-names">
                <li v-for="name in visibleNames" :key="name" class="saved">
                    <button
                        type="button"
                        class="row"
                        data-test="saved-name"
                        :aria-pressed="isNamePicked(name)"
                        @click="pickName(name)"
                    >
                        {{ name }}
                    </button>
                    <button
                        type="button"
                        class="row forget"
                        data-test="forget-name"
                        :aria-label="$t('Forget :name', { name })"
                        :title="$t('Forget :name', { name })"
                        @click="removeName(name)"
                    >
                        <span aria-hidden="true">&times;</span>
                    </button>
                </li>
            </ul>
        </template>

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
            ref="typedField"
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
.sub {
    margin: 0.25rem 0 0;
    font-size: 1rem;
    color: var(--text-muted);
}
.saved {
    display: flex;
    gap: 0.5rem;
}
.saved .row:first-child {
    flex: 1;
}
.row.forget {
    flex: none;
    width: 3.5rem;
    padding: 0;
    text-align: center;
    font-size: 1.5rem;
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
