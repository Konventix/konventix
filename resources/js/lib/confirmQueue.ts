import type { Ref } from 'vue';
import { ref } from 'vue';

export type ConfirmOptions = {
    title: string;
    body?: string;
    confirmLabel: string;
    cancelLabel?: string;
    destructive?: boolean;
};

type Focusable = { isConnected: boolean; focus: () => void };

/**
 * D-TBL-09: one themed confirmation instead of `window.confirm()`. One
 * question at a time; asking again cancels the open one, and a second
 * settle is ignored, so an action behind it runs at most once.
 *
 * Focus (R11): a dropdown-menu trigger vanishes with its menu, so the host
 * calls `restoreFocus()` from the dialog's close-auto-focus, i.e. after
 * reka's own focus handling. The target is the explicit `returnFocusTo`
 * (the "⋯" button) or else whatever was focused when asked. `activeElement`
 * is injectable for tests; the default is guarded for SSR.
 */
export function createConfirmQueue(
    activeElement: () => Focusable | null = () =>
        typeof document === 'undefined'
            ? null
            : (document.activeElement as Focusable | null),
) {
    const current: Ref<ConfirmOptions | null> = ref(null);
    let resolver: ((answer: boolean) => void) | null = null;
    let lastFocus: Focusable | null = null;

    function settle(answer: boolean): void {
        const resolve = resolver;
        resolver = null;
        current.value = null;
        resolve?.(answer);
    }

    function restoreFocus(): void {
        const target = lastFocus;
        lastFocus = null;

        if (target?.isConnected) {
            target.focus();
        }
    }

    function ask(
        options: ConfirmOptions,
        returnFocusTo?: Focusable | null,
    ): Promise<boolean> {
        if (resolver !== null) {
            settle(false);
        }

        lastFocus = returnFocusTo ?? activeElement();
        current.value = options;

        return new Promise<boolean>((resolve) => {
            resolver = resolve;
        });
    }

    return { current, ask, settle, restoreFocus };
}
