import { router } from '@inertiajs/vue3';
import { isStaleSelection } from '@/lib/themeFollow';
import { applyThemeStylesheet, pickThemeStylesheet } from '@/lib/themePicker';

type Selection = Konventix.Platform.Data.ThemeSelectionData;

let appliedGeneration: number | null = null;

/**
 * Wears a selection a fresh server response carried, unless the page
 * already wears a newer one. Called for visits and by the settings page
 * after a saved choice; never for history restores.
 */
export function applyThemeSelection(selection: Selection | null): void {
    if (typeof document === 'undefined') {
        return;
    }

    if (
        selection !== null &&
        isStaleSelection(appliedGeneration, selection.generation)
    ) {
        return;
    }

    appliedGeneration = selection?.generation ?? null;

    applyThemeStylesheet(
        document,
        selection === null
            ? { themeId: null, url: null, fallbackUrl: null }
            : pickThemeStylesheet(selection),
    );
}

/**
 * Keeps the theme stylesheet in step with the page after the head script
 * chose it once (ADR-0074, D-THM-08): a member who picks another theme in
 * settings, signs in or signs out sees the result without a reload.
 *
 * It listens to `success`, which a visit fires (a prefetch cache hit
 * included) — not `navigate`, which Inertia also fires for history pages
 * (popstate, back/forward loads), whose props can be stale. A cached
 * prefetch of the same generation can still carry an older choice; the
 * selector flushes the prefetch cache after a saved choice, and the
 * generation guard covers resets. Only a visit whose props carry `themeSelection` acts — a partial reload that
 * left the prop out says nothing about the theme.
 */
export function followThemeSelection(): void {
    if (typeof document === 'undefined') {
        return;
    }

    router.on('success', (event) => {
        const props = event.detail.page.props as Record<string, unknown>;

        if (!('themeSelection' in props)) {
            return;
        }

        applyThemeSelection(props.themeSelection as Selection | null);
    });
}
