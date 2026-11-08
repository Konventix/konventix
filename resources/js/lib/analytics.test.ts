import { beforeEach, describe, expect, it } from 'vitest';
import {
    allowedQuery,
    reportPage,
    resetAnalytics,
    startAnalytics,
    track,
} from '@/lib/analytics';
import type { AnalyticsWindow } from '@/lib/analytics';

type Call = [string, Record<string, unknown> | undefined];

function fakeWindow(search = ''): AnalyticsWindow & { calls: Call[] } {
    const calls: Call[] = [];
    const plausible = Object.assign(
        (name: string, options?: Record<string, unknown>) => {
            calls.push([name, options]);
        },
        {} as Record<string, unknown>,
    );

    return {
        calls,
        location: { origin: 'https://sxlan.test', host: 'sxlan.test', search },
        document: { referrer: '' },
        plausible: plausible as unknown as AnalyticsWindow['plausible'],
    };
}

const page = (
    url: string,
    analytics: Konventix.Platform.Data.AnalyticsPageData | null,
) => ({ url, props: { analytics } });

const data = (
    path: string,
    goals: Konventix.Platform.Data.AnalyticsGoalData[] = [],
    events: Konventix.Platform.Data.AnalyticsGoalData[] = [],
): Konventix.Platform.Data.AnalyticsPageData => ({ path, goals, events });

beforeEach(() => resetAnalytics());

describe('allowedQuery', () => {
    it('keeps utm_* and ref with plain values, and nothing else', () => {
        expect(
            allowedQuery(
                '?utm_source=mail&token=SECRET&ref=friend&email=a%40b.de&utm_x=a%40b.de',
            ),
        ).toBe('?utm_source=mail&ref=friend');
        expect(allowedQuery('?page=2')).toBe('');
        expect(allowedQuery('')).toBe('');
    });
});

describe('startAnalytics', () => {
    it('does nothing at all when the server sent no analytics prop', () => {
        const win = fakeWindow();
        let subscribed = false;

        startAnalytics(page('/', null), () => (subscribed = true), win);

        expect(subscribed).toBe(false);
        expect(win.calls).toEqual([]);
    });

    it('inits the tracker for the relay with automatic tracking off and sends the first masked pageview', () => {
        const win = fakeWindow('?utm_source=mail&token=SECRET');
        const initial = page('/events/summer-lan', data('/events/summer-lan'));
        let options: Record<string, unknown> | null = null;

        win.plausible = Object.assign(win.plausible as object, {
            init: (o: Record<string, unknown>) => (options = o),
        }) as AnalyticsWindow['plausible'];

        startAnalytics(initial, () => undefined, win);

        expect(options).toMatchObject({
            endpoint: 'https://sxlan.test/site/e',
            autoCapturePageviews: false,
            outboundLinks: false,
            fileDownloads: false,
            formSubmissions: false,
        });
        expect(win.calls).toEqual([
            [
                'pageview',
                {
                    url: 'https://sxlan.test/events/summer-lan?utm_source=mail',
                },
            ],
        ]);
    });

    it('does not count the initial navigate event a second time, but the next visit', () => {
        const win = fakeWindow();
        const initial = page('/events/a', data('/events/a'));
        let listener: (p: ReturnType<typeof page>) => void = () => undefined;

        startAnalytics(initial, (l) => (listener = l), win);
        listener({ ...initial });
        expect(win.calls).toHaveLength(1);

        listener(page('/events/b', data('/events/b')));
        expect(win.calls).toHaveLength(2);
        expect(win.calls[1][1]).toEqual({ url: 'https://sxlan.test/events/b' });
    });
});

describe('reportPage', () => {
    it('sends the goals of a page with its view, and not again for a reload of the same path', () => {
        const win = fakeWindow();
        const goal = [{ name: 'Checkout started', props: null, revenue: null }];

        reportPage(page('/cart/confirm', data('/cart/confirm', goal)), win);
        reportPage(page('/cart/confirm?x=1', data('/cart/confirm', goal)), win);

        expect(win.calls.map(([name]) => name)).toEqual([
            'pageview',
            'Checkout started',
        ]);
    });

    it('sends one-time events every time they arrive, with revenue and props', () => {
        const win = fakeWindow();
        const purchase = {
            name: 'Purchase completed',
            props: { event: 'summer-lan' },
            revenue: { amount: '83.30', currency: 'EUR' },
        };

        reportPage(
            page('/my/orders/01HX', data('/my/orders/:order', [], [purchase])),
            win,
        );

        expect(win.calls[1]).toEqual([
            'Purchase completed',
            {
                props: { event: 'summer-lan' },
                revenue: { amount: '83.30', currency: 'EUR' },
                url: 'https://sxlan.test/my/orders/:order',
            },
        ]);
    });

    it('never puts the real URL, an id or a token into what it sends', () => {
        const win = fakeWindow('?token=SECRET&utm_campaign=lan');

        reportPage(
            page(
                '/my/orders/01HZX3K9V8Q1M2N3P4R5S6T7UW?token=SECRET',
                data('/my/orders/:order'),
            ),
            win,
        );

        const sent = JSON.stringify(win.calls);

        expect(sent).not.toContain('01HZX3K9V8Q1M2N3P4R5S6T7UW');
        expect(sent).not.toContain('SECRET');
        expect(sent).toContain('/my/orders/:order?utm_campaign=lan');
    });

    it('reports nothing for a page without the prop', () => {
        const win = fakeWindow();

        reportPage(page('/x', null), win);

        expect(win.calls).toEqual([]);
    });
});

describe('track', () => {
    it('is a no-op before the first report and where analytics is off', () => {
        const win = fakeWindow();

        track('Seat chosen', {}, win);

        expect(win.calls).toEqual([]);
    });

    it('sends with the current masked url once analytics is on, and swallows tracker errors', () => {
        const win = fakeWindow();

        reportPage(
            page('/seat', data('/my/registrations/:registration/seat')),
            win,
        );
        track('Seat chosen', { props: { event: 'summer-lan' } }, win);

        expect(win.calls[1]).toEqual([
            'Seat chosen',
            {
                props: { event: 'summer-lan' },
                url: 'https://sxlan.test/my/registrations/:registration/seat',
            },
        ]);

        win.plausible = (() => {
            throw new Error('tracker blew up');
        }) as unknown as AnalyticsWindow['plausible'];

        expect(() => track('Seat chosen', {}, win)).not.toThrow();
    });
});

describe('the tracker guard', () => {
    it('replaces a raw url and drops an internal referrer before anything is sent', () => {
        const win = fakeWindow();
        let options: Record<string, unknown> = {};

        win.plausible = Object.assign(win.plausible as object, {
            init: (o: Record<string, unknown>) => (options = o),
        }) as AnalyticsWindow['plausible'];

        startAnalytics(
            page('/my/orders/01HX', data('/my/orders/:order')),
            () => undefined,
            win,
        );

        const transform = options.transformRequest as (
            r: Record<string, unknown>,
        ) => Record<string, unknown>;

        expect(
            transform({
                u: 'https://sxlan.test/my/orders/01HX?token=SECRET',
                r: 'https://sxlan.test/my/orders/01HX',
            }),
        ).toEqual({ u: 'https://sxlan.test/my/orders/:order', r: null });

        expect(
            transform({
                u: 'https://sxlan.test/my/orders/:order',
                r: 'https://example.org/',
            }),
        ).toEqual({
            u: 'https://sxlan.test/my/orders/:order',
            r: 'https://example.org/',
        });
    });
});
