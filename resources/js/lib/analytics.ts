/**
 * Plausible in the browser (#90, D-ANA-01..03, ADR-0101).
 *
 * The tracker script itself is a tag the server renders only when analytics
 * is on for the brand (`resources/views/app.blade.php`, relayed from this
 * very host as `/site/s.js`); everything else is here, in the bundle, because
 * the CSP allows no inline script. Nothing in this file runs unless the
 * server sent the `analytics` prop, so off means off: no stub, no request.
 *
 * What may leave the browser: the page's path as the SERVER masked it (the
 * route's pattern, ids and tokens already replaced by `:name`), the query keys
 * `utm_*` and `ref`, a goal's name and its public properties. The tracker's
 * own `location.href`, internal referrers, outbound links, downloads and form
 * submissions are switched off or rewritten below.
 */
type Goal = Konventix.Platform.Data.AnalyticsGoalData;
type PageData = Konventix.Platform.Data.AnalyticsPageData;

type PlausibleOptions = {
    props?: Record<string, string>;
    revenue?: { amount: string; currency: string };
    url?: string;
};

type PlausibleFn = ((name: string, options?: PlausibleOptions) => void) & {
    q?: unknown[];
    o?: unknown;
    init?: (options?: unknown) => void;
};

/** The slice of `window` this file touches, so a test can hand in a fake. */
export type AnalyticsWindow = {
    location: { origin: string; host: string; search: string };
    document: { referrer: string };
    plausible?: PlausibleFn;
};

/** Where the relay lives on the brand's own host (D-ANA-03). */
export const EVENT_PATH = '/site/e';

const QUERY_KEY = /^(utm_[a-z_]{1,30}|ref)$/;
const QUERY_VALUE = /^[\w.~+ -]{1,100}$/;

/** The query a URL may carry to Plausible: `utm_*` and `ref`, short plain values. */
export function allowedQuery(search: string): string {
    const kept = new URLSearchParams();

    for (const [key, value] of new URLSearchParams(search)) {
        if (QUERY_KEY.test(key) && QUERY_VALUE.test(value)) {
            kept.append(key, value);
        }
    }

    const query = kept.toString();

    return query === '' ? '' : `?${query}`;
}

type State = {
    active: boolean;
    /** The masked URL of the page on screen. */
    currentUrl: string | null;
    /** Every masked URL handed to the tracker; anything else in `u` is a raw one. */
    produced: Set<string>;
    lastPath: string | null;
    lastEvents: unknown;
};

const state: State = {
    active: false,
    currentUrl: null,
    produced: new Set(),
    lastPath: null,
    lastEvents: null,
};

/** For tests: forget everything. */
export function resetAnalytics(): void {
    state.active = false;
    state.currentUrl = null;
    state.produced = new Set();
    state.lastPath = null;
    state.lastEvents = null;
}

/**
 * Plausible's init stub, as code instead of the inline snippet. Works in
 * either load order: before the (deferred) tracker it parks the options and
 * the tracker picks them up; after it, `init` is the tracker's own.
 */
function installTracker(win: AnalyticsWindow): void {
    const stub: PlausibleFn =
        win.plausible ??
        Object.assign((...args: unknown[]) => {
            (stub.q = stub.q ?? []).push(args);
        }, {} as Partial<PlausibleFn>);

    stub.init =
        stub.init ??
        ((options?: unknown) => {
            stub.o = options ?? {};
        });
    win.plausible = stub;

    stub.init({
        endpoint: `${win.location.origin}${EVENT_PATH}`,
        // Pageviews are sent by hand, with the masked URL.
        autoCapturePageviews: false,
        // Only the funnel is measured: no link, download or form telemetry.
        outboundLinks: false,
        fileDownloads: false,
        formSubmissions: false,
        transformRequest: (request: Record<string, unknown>) =>
            guard(win, request),
    });
}

/**
 * The last line of defence on every request the tracker builds: a `u` that
 * is not one of ours (the tracker's default is `location.href`) becomes the
 * current masked URL, and a referrer from this very site (a real URL with
 * real ids) is dropped.
 */
function guard(
    win: AnalyticsWindow,
    request: Record<string, unknown>,
): Record<string, unknown> {
    if (typeof request.u !== 'string' || !state.produced.has(request.u)) {
        request.u = state.currentUrl ?? `${win.location.origin}/`;
    }

    if (typeof request.r === 'string') {
        try {
            if (new URL(request.r).host === win.location.host) {
                request.r = null;
            }
        } catch {
            request.r = null;
        }
    }

    return request;
}

function send(win: AnalyticsWindow, name: string, options: PlausibleOptions) {
    try {
        win.plausible?.(name, options);
    } catch {
        // Analytics never breaks a page.
    }
}

/** A goal from code. A no-op unless analytics is on and the page has reported. */
export function track(
    name: string,
    options: Omit<PlausibleOptions, 'url'> = {},
    win: AnalyticsWindow | undefined = globalWindow(),
): void {
    if (!state.active || win === undefined || state.currentUrl === null) {
        return;
    }

    send(win, name, { ...options, url: state.currentUrl });
}

function goalOptions(goal: Goal): Omit<PlausibleOptions, 'url'> {
    return {
        ...(goal.props ? { props: goal.props } : {}),
        ...(goal.revenue ? { revenue: goal.revenue } : {}),
    };
}

/**
 * Reports one Inertia page: the page view and the goals its render counts as
 * when the path changed (a reload of the same page is not a second visit), and
 * the one-time events every time they arrive (the server hands each out once).
 */
export function reportPage(
    page: { url: string; props: { analytics?: PageData | null } },
    win: AnalyticsWindow | undefined = globalWindow(),
): void {
    const analytics = page.props.analytics;

    if (!analytics || win === undefined || win.plausible === undefined) {
        return;
    }

    state.active = true;

    const realPath = page.url.split('?')[0];
    const url = `${win.location.origin}${analytics.path}${allowedQuery(win.location.search)}`;

    state.currentUrl = url;
    state.produced.add(url);

    if (realPath !== state.lastPath) {
        state.lastPath = realPath;
        send(win, 'pageview', { url });

        for (const goal of analytics.goals) {
            send(win, goal.name, { ...goalOptions(goal), url });
        }
    }

    // Identity, not content: Inertia hands the same array to a second
    // listener for the same visit.
    if (analytics.events !== state.lastEvents) {
        state.lastEvents = analytics.events;

        for (const event of analytics.events) {
            send(win, event.name, { ...goalOptions(event), url });
        }
    }
}

/**
 * Starts analytics for this document when the server said so (the initial
 * page carries a non-null `analytics`), then follows every Inertia visit.
 */
export function startAnalytics(
    initialPage: { url: string; props: { analytics?: PageData | null } },
    onNavigate: (
        listener: (page: {
            url: string;
            props: { analytics?: PageData | null };
        }) => void,
    ) => void,
    win: AnalyticsWindow | undefined = globalWindow(),
): void {
    if (win === undefined || !initialPage.props.analytics) {
        return;
    }

    installTracker(win);
    reportPage(initialPage, win);

    // Inertia fires `navigate` for the initial page too, with a copy of it:
    // the first event that is the page already reported is not a visit.
    let initial: string | null = JSON.stringify([
        initialPage.url,
        initialPage.props.analytics,
    ]);

    onNavigate((page) => {
        const first = initial;

        initial = null;

        if (first === JSON.stringify([page.url, page.props.analytics])) {
            return;
        }

        reportPage(page, win);
    });
}

function globalWindow(): AnalyticsWindow | undefined {
    return typeof window === 'undefined'
        ? undefined
        : (window as unknown as AnalyticsWindow);
}
