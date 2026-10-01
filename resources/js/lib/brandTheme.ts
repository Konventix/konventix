import { router } from '@inertiajs/vue3';
import { applyThemeStylesheet, pickThemeStylesheet } from '@/lib/themePicker';

/**
 * Keeps the theme stylesheet in step with the page after the head script
 * chose it once (ADR-0074, D-THM-08): a member who picks another theme in
 * settings, signs in or signs out sees the result without a reload. Only a
 * visit whose props carry `themeSelection` acts — a partial reload that
 * left the prop out says nothing about the theme.
 */
export function followThemeSelection(): void {
    if (typeof document === 'undefined') {
        return;
    }

    router.on('navigate', (event) => {
        const props = event.detail.page.props as Record<string, unknown>;

        if (!('themeSelection' in props)) {
            return;
        }

        const selection =
            props.themeSelection as Konventix.Platform.Data.ThemeSelectionData | null;

        applyThemeStylesheet(
            document,
            selection === null
                ? { themeId: null, url: null, fallbackUrl: null }
                : pickThemeStylesheet(selection),
        );
    });
}
