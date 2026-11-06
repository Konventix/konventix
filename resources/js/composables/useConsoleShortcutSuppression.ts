import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Pages that own plain keys of their own (the seat plan editor: v, s, l, t, d, r,
 * space) call `suppressConsoleShortcuts()` in `setup`, and the console's plain-key
 * shortcuts (#677) stay silent while they are open: `g s` must not switch the
 * editor's tool, and the editor must not lose a key. `Ctrl/Cmd+K` still works.
 *
 * A counter, so two such components at once do not release each other.
 */
const holders = ref(0);

export function suppressConsoleShortcuts(): void {
    onMounted(() => {
        holders.value += 1;
    });
    onBeforeUnmount(() => {
        holders.value -= 1;
    });
}

export function consoleShortcutsSuppressed(): boolean {
    return holders.value > 0;
}
