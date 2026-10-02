import type { Ref } from 'vue';
import { ref } from 'vue';

export type ConfirmOptions = {
    title: string;
    body?: string;
    confirmLabel: string;
    destructive?: boolean;
};

type Focusable = { isConnected: boolean; focus: () => void };

/**
 * D-TBL-09: one themed confirmation instead of `window.confirm()`. One
 * question at a time; asking again cancels the open one, and a second
 * settle is ignored, so an action behind it runs at most once.
 *
 * The element focused when the question is asked gets focus back on settle
 * if it is still in the document: a dropdown-menu trigger vanishes with its
 * menu, so the dialog's own focus return has nothing to go back to (R11).
 * `activeElement` is injectable for tests; the default is guarded for SSR.
 */
export function createConfirmQueue(
    activeElement: () => Focusable | null = () =>
        typeof document === 'undefined' ? null : (document.activeElement as Focusable | null),
) {
    const current: Ref<ConfirmOptions | null> = ref(null);
    let resolver: ((answer: boolean) => void) | null = null;
    let returnTo: Focusable | null = null;

    function settle(answer: boolean): void {
        const resolve = resolver;
        const target = returnTo;
        resolver = null;
        returnTo = null;
        current.value = null;
        resolve?.(answer);

        if (resolve !== null && target?.isConnected) {
            target.focus();
        }
    }

    function ask(options: ConfirmOptions): Promise<boolean> {
        if (resolver !== null) {
            settle(false);
        }

        returnTo = activeElement();
        current.value = options;

        return new Promise<boolean>((resolve) => {
            resolver = resolve;
        });
    }

    return { current, ask, settle };
}
