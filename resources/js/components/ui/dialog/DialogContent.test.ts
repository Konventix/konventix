import { describe, expect, it } from 'vitest';
import alertPrimitive from '../alert-dialog/AlertDialogContent.vue?raw';
import primitive from './DialogContent.vue?raw';

/**
 * GitLab #493: the shared dialog caps its height to the visible viewport and
 * scrolls, so a long dialog keeps its header and its save button reachable on
 * a phone. Callers must not bring their own caps back: a `vh` cap hides the
 * footer behind the browser chrome, and a second scroll box nests badly.
 */
const sources = import.meta.glob<string>(
    ['/resources/js/**/*.vue', '/app-modules/*/resources/js/**/*.vue'],
    { query: '?raw', import: 'default', eager: true },
);

describe('DialogContent', () => {
    it('caps its height to the visible viewport and scrolls', () => {
        expect(primitive).toContain('max-h-[calc(100dvh-2rem)]');
        expect(primitive).toContain('overflow-y-auto');
    });

    it('gives the alert dialog the same cap', () => {
        expect(alertPrimitive).toContain('max-h-[calc(100dvh-2rem)]');
        expect(alertPrimitive).toContain('overflow-y-auto');
    });

    it('is the only place a dialog sets its height or overflow', () => {
        expect(Object.keys(sources).length).toBeGreaterThan(100);

        const offenders = Object.entries(sources)
            .filter(
                ([file]) =>
                    !file.includes('/components/ui/dialog/') &&
                    !file.includes('/components/ui/alert-dialog/') &&
                    // A full-height side panel built on reka's own
                    // DialogContent: its `h-full`/`inset-y-0` is the design.
                    !file.includes('/components/ui/sheet/') &&
                    // The search palette fills a phone's screen (#677): it
                    // needs the full height there, and caps itself above `sm`.
                    !file.endsWith('/components/admin/search/SearchPalette.vue'),
            )
            .filter(([, source]) =>
                /<(Alert)?DialogContent\b[^>]*\bclass="[^"]*(?<![\w-])(max-h-|min-h-|h-|overflow-)/.test(
                    source,
                ),
            )
            .map(([file]) => file);

        expect(offenders, 'let ui/dialog/DialogContent cap and scroll').toEqual([]);
    });
});
