import { describe, expect, it } from 'vitest';
import type { Component } from 'vue';
import { createSSRApp, defineComponent, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import {
    configureDateTime,
    dateTimeSettingsOf,
    formatDateTime,
    withDateTimeSettings,
} from '@/lib/datetime';
import { formatMoney } from '@/lib/money';
import { activeLanguage, provideRenderContext } from '@/lib/renderContext';

/**
 * The SSR process renders many visitors at once (#653). A component that
 * awaits in `setup` is the interleaving point real pages have — an async
 * block, a lazily loaded component — and what it renders *after* the await
 * must still be written for its own visitor.
 */
const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

const Cell = defineComponent({
    render: () =>
        h(
            'p',
            `${formatDateTime('2026-11-20T18:05:00+00:00')} ${formatMoney('1234.5', 'EUR')} ${activeLanguage()}`,
        ),
});

function pageAfter(ms: number): Component {
    return defineComponent({
        async setup() {
            await pause(ms);

            return () => h('div', [h(Cell)]);
        },
    });
}

/** What `app.ts`'s `withApp` does under SSR, from the same page props. */
function appFor(
    page: Component,
    chain: string[],
    props: Parameters<typeof dateTimeSettingsOf>[0],
) {
    const app = createSSRApp(page);

    provideRenderContext(app, {
        language: chain[0],
        dateTime: dateTimeSettingsOf(props),
    });

    return app;
}

const german = {
    auth: { user: { timezone: 'Europe/Berlin' } },
    dateTimeFormat: { date: 'DD.MM.YYYY', time: '24h' },
} as const;

const american = {
    auth: { user: { timezone: 'America/New_York' } },
    dateTimeFormat: { date: 'MM/DD/YYYY', time: '12h' },
} as const;

describe('a render carries its own language and date settings', () => {
    it('keeps two concurrent renders apart, whoever finishes first', async () => {
        // The German render awaits longest, so the American one has set up
        // and finished before it resumes: with process-wide state the German
        // page came out in New York's zone, format and language.
        const [de, en] = await Promise.all([
            renderToString(
                appFor(pageAfter(30), ['de_formal', 'de', 'en'], german),
            ),
            renderToString(appFor(pageAfter(5), ['en'], american)),
        ]);

        const plain = (html: string) => html.replace(/[  ]/g, ' ');

        expect(plain(de)).toContain('20.11.2026 19:05 1.234,50 € de_formal');
        expect(plain(en)).toContain('11/20/2026 1:05 PM €1,234.50 en');
    });

    it('keeps many interleaved renders apart', async () => {
        const html = await Promise.all(
            Array.from({ length: 24 }, (_, index) =>
                renderToString(
                    index % 2 === 0
                        ? appFor(pageAfter(index), ['de'], german)
                        : appFor(pageAfter(24 - index), ['en'], american),
                ),
            ),
        );

        html.forEach((out, index) => {
            expect(out).toContain(
                index % 2 === 0 ? '20.11.2026' : '11/20/2026',
            );
        });
    });

    it('never writes the module settings a render does not own', async () => {
        configureDateTime({
            timezone: null,
            dateFormat: 'YYYY-MM-DD',
            timeFormat: '24h',
        });

        const out = await renderToString(
            appFor(pageAfter(1), ['de'], american),
        );

        expect(out).toContain('11/20/2026 1:05 PM');

        // Outside any render the module settings are what answers (the
        // browser's case), untouched by the render above.
        expect(formatDateTime('2026-11-20T18:05:00+00:00')).toMatch(
            /^2026-11-20 /,
        );

        configureDateTime(dateTimeSettingsOf());
    });

    it('lets a preview override the settings of the render it is in', async () => {
        const Preview = defineComponent({
            render: () =>
                h(
                    'p',
                    withDateTimeSettings({ dateFormat: 'YYYY-MM-DD' }, () =>
                        formatDateTime('2026-11-20T18:05:00+00:00'),
                    ),
                ),
        });

        const out = await renderToString(appFor(Preview, ['en'], american));

        // Date overridden, the render's own zone and 12-hour clock kept.
        expect(out).toContain('2026-11-20 1:05 PM');
    });
});

describe('dateTimeSettingsOf', () => {
    it('reads the person’s zone and the operator’s conventions', () => {
        expect(dateTimeSettingsOf(american)).toEqual({
            timezone: 'America/New_York',
            dateFormat: 'MM/DD/YYYY',
            timeFormat: '12h',
        });
    });

    it('defaults for a guest on an instance with no stored conventions', () => {
        expect(dateTimeSettingsOf({ auth: { user: null } })).toEqual({
            timezone: null,
            dateFormat: 'DD.MM.YYYY',
            timeFormat: '24h',
        });
    });
});
