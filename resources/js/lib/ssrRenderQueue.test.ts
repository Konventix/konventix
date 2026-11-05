// @vitest-environment node
import { I18n, i18nVue, trans } from 'laravel-vue-i18n';
import { describe, expect, it, vi } from 'vitest';
import { createSSRApp, defineAsyncComponent, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { oneRenderAtATime } from './ssrRenderQueue';

const catalogs: Record<string, Record<string, string>> = {
    de: { Tickets: 'Eintrittskarten' },
    en: {},
};

/**
 * What the SSR entry does per page, with the real plugin and the real renderer:
 * the language is set for the whole process, then a lazily loaded component
 * translates after an await. `gate` holds that component back until the test
 * lets it go, which is what a chunk load does on a cold process.
 */
function renderPage(gate: Promise<void>) {
    return async (lang: string): Promise<string> => {
        const app = createSSRApp({
            render: () =>
                h(
                    defineAsyncComponent(async () => {
                        await gate;

                        return { render: () => h('p', trans('Tickets')) };
                    }),
                ),
        });

        app.use(i18nVue, {
            lang,
            fallbackLang: 'en',
            fallbackMissingTranslations: true,
            resolve: (requested: string) => catalogs[requested] ?? {},
        });
        I18n.getSharedInstance().setLanguage({
            lang,
            messages: catalogs[lang] ?? {},
        });

        return renderToString(app);
    };
}

function deferred() {
    let open = (): void => undefined;
    const gate = new Promise<void>((resolve) => {
        open = resolve;
    });

    return { gate, open };
}

/** Lets everything already scheduled run, so the renders get to overlap. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('translations under overlapping renders', () => {
    it('come out in the wrong language when renders overlap', async () => {
        const { gate, open } = deferred();
        const render = renderPage(gate);

        const german = render('de');
        await settle();
        const english = render('en');
        await settle();
        open();

        // The reason the queue exists: this German visitor reads English.
        expect(await german).toContain('Tickets');
        expect(await english).toContain('Tickets');
    });

    it('come out right when the renders queue', async () => {
        const { gate, open } = deferred();
        const render = oneRenderAtATime(renderPage(gate));

        const german = render('de');
        await settle();
        const english = render('en');
        await settle();
        open();

        expect(await german).toContain('Eintrittskarten');
        expect(await english).toContain('Tickets');
    });
});

describe('oneRenderAtATime', () => {
    it('runs renders in order, one finishing before the next starts', async () => {
        const events: string[] = [];
        const render = oneRenderAtATime(async (page: string) => {
            events.push(`start ${page}`);
            await settle();
            events.push(`end ${page}`);

            return page;
        });

        await expect(
            Promise.all([render('a'), render('b'), render('c')]),
        ).resolves.toEqual(['a', 'b', 'c']);
        expect(events).toEqual([
            'start a',
            'end a',
            'start b',
            'end b',
            'start c',
            'end c',
        ]);
    });

    it('keeps going after a render fails', async () => {
        const render = oneRenderAtATime(async (page: string) => {
            if (page === 'broken') {
                throw new Error('render failed');
            }

            return page;
        });

        const broken = render('broken');
        const next = render('next');

        await expect(broken).rejects.toThrow('render failed');
        await expect(next).resolves.toBe('next');
    });

    it('turns a render that throws at once into a failed render, not a stuck queue', async () => {
        const render = oneRenderAtATime((page: string): Promise<string> => {
            if (page === 'broken') {
                throw new Error('threw synchronously');
            }

            return Promise.resolve(page);
        });

        await expect(render('broken')).rejects.toThrow('threw synchronously');
        await expect(render('next')).resolves.toBe('next');
    });

    it('drops a render the gateway has already given up on, without rendering it', async () => {
        let time = 0;
        const rendered: string[] = [];
        const { gate, open } = deferred();
        const render = oneRenderAtATime(
            async (page: string) => {
                rendered.push(page);
                await gate;

                return page;
            },
            { giveUpAfterMs: 2_000, now: () => time },
        );

        const slow = render('slow');
        const abandoned = render('abandoned');
        await settle();
        time = 2_001;
        const fresh = render('fresh');
        open();

        await expect(slow).resolves.toBe('slow');
        await expect(abandoned).rejects.toThrow('dropped');
        await expect(fresh).resolves.toBe('fresh');
        expect(rendered).toEqual(['slow', 'fresh']);
    });

    it('moves on from a render that never settles', async () => {
        vi.useFakeTimers();

        try {
            const render = oneRenderAtATime(
                (page: string): Promise<string> =>
                    page === 'stuck'
                        ? new Promise(() => undefined)
                        : Promise.resolve(page),
                { renderLimitMs: 5_000, giveUpAfterMs: 60_000 },
            );

            const stuck = render('stuck');
            const next = render('next');
            const failure = expect(stuck).rejects.toThrow('over 5000 ms');

            await vi.advanceTimersByTimeAsync(5_000);

            await failure;
            await expect(next).resolves.toBe('next');
        } finally {
            vi.useRealTimers();
        }
    });
});
