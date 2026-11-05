import { computed, ref } from 'vue';

/**
 * The one shared state of the console search palette (#677), module-level like
 * `useCookieSettingsDialog`: the sidebar's field and button, and later the keyboard
 * shortcut layer (`Ctrl/Cmd+K`, `/`, `s`), all open the same dialog instance.
 *
 * Open it from anywhere with `useSearchPalette().open('optional term')`. The
 * palette remembers the element that had focus when it was opened and hands focus
 * back there when it closes without having navigated.
 */
const isOpen = ref(false);
const initialTerm = ref('');
let opener: HTMLElement | null = null;

export function useSearchPalette() {
    function open(term = ''): void {
        if (typeof document !== 'undefined') {
            opener =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
        }

        initialTerm.value = term;
        isOpen.value = true;
    }

    function close(): void {
        isOpen.value = false;
    }

    /** Where focus goes back to; null when it is gone from the page. */
    function returnFocusTarget(): HTMLElement | null {
        return opener?.isConnected ? opener : null;
    }

    return {
        isOpen: computed({
            get: () => isOpen.value,
            set: (value: boolean) => {
                isOpen.value = value;
            },
        }),
        initialTerm: computed(() => initialTerm.value),
        open,
        close,
        returnFocusTarget,
    };
}
