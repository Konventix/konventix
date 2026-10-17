import { nextTick } from 'vue';

export type NavigateEventRouter = {
    on(
        event: 'navigate',
        callback: (event: CustomEvent<{ page: { url: string } }>) => void,
    ): () => void;
};

function pathnameOf(url: string): string {
    return url.split(/[?#]/, 1)[0];
}

/**
 * True when a `navigate` lands on a different page than the one before it,
 * i.e. the pathname changed. A visit that only changes the query string or
 * the hash (a gallery lightbox opening, a filter, a pagination link) is the
 * same page: focus stays where the person is and nothing is announced.
 */
export function isNewPage(previousUrl: string | null, url: string): boolean {
    return previousUrl !== null && pathnameOf(previousUrl) !== pathnameOf(url);
}

/**
 * WCAG 2.4.3 (#181, `.ai/rules/js.md`): after a client-side visit lands,
 * focus belongs on `<main id="main-content">`, so a screen reader starts
 * reading the new page instead of staying on the old link.
 *
 * Inertia 3 fires `navigate` on the initial load too (skipped: the browser
 * already starts at the top), after back/forward, and for a visit served
 * from the prefetch cache (`cached: true`, still a real visit). Same-URL
 * reloads and partial reloads are `replace` visits and fire no `navigate`;
 * the pathname comparison guards the rest. An explicit `replace: true` visit to
 * a new page fires no `navigate` either and keeps focus where it is.
 */
export function focusOnNavigate(router: NavigateEventRouter): () => void {
    let previousUrl: string | null = null;

    return router.on('navigate', (event) => {
        const url = event.detail.page.url;
        const isNew = isNewPage(previousUrl, url);
        previousUrl = url;

        if (!isNew || typeof document === 'undefined') {
            return;
        }

        void nextTick(() => document.getElementById('main-content')?.focus());
    });
}
