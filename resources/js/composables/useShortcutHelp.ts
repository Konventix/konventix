import { computed, ref } from 'vue';

/**
 * The state of the keyboard shortcuts dialog (#677), module-level like
 * `useSearchPalette`: the `?` key and the sidebar's button open the same one.
 */
const isOpen = ref(false);

export function useShortcutHelp() {
    return {
        isOpen: computed({
            get: () => isOpen.value,
            set: (value: boolean) => {
                isOpen.value = value;
            },
        }),
        open: () => {
            isOpen.value = true;
        },
        close: () => {
            isOpen.value = false;
        },
    };
}
