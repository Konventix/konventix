import { echo } from '@laravel/echo-vue';
import type { Ref } from 'vue';
import { computed, reactive, readonly, watch } from 'vue';
import type { InboxNotification, InboxState } from './notificationInbox';
import {
    applyFeed,
    archive as applyArchive,
    archiveRead as applyArchiveRead,
    bumpRevision,
    emptyInbox,
    failFeed,
    markAllRead as applyMarkAllRead,
    markRead as applyMarkRead,
    receive,
    retryFeed,
} from './notificationInbox';

/**
 * One inbox per browser page (#294, ADR-0041 point 6). Module-scoped on
 * purpose: the persistent layout mounts the bell more than once, and every
 * mount must see the same list. The feed is fetched once per signed-in
 * person — never per Inertia visit (lessons-from-lancore #5) — and the
 * `notification.received` push over Reverb keeps it current in between.
 *
 * The subscription follows the account, not the component: a bell that
 * unmounts (the console shell replacing the brand shell) must not tear down
 * the channel the other bell still reads from, and a guest subscribes to
 * nothing at all — a private channel with an empty id is a 403 from
 * `/broadcasting/auth` on every logged-out page. Signing out and in as
 * someone else in the same tab starts the inbox over.
 *
 * The feed comes first and the socket second, and the socket may fail
 * without taking the feed with it. On the operator console host there is
 * no brand and therefore no Reverb key (ADR-0025, ADR-0029), so `echo()`
 * throws inside `app.ts`'s configuration — an exception that used to fire
 * before the fetch line was reached and left the bell on "Loading…" for as
 * long as the page lived.
 */
/**
 * The URLs the inbox talks to. The bell hands them in from the
 * Wayfinder helpers (`@/routes/notifications`); the composable imports
 * none itself, so it stays a module vitest can load without the generated
 * route files — they are not committed and absent in the pipeline's
 * test:js job, which runs on node_modules alone.
 */
export type InboxEndpoints = {
    feed: string;
    read: (notificationId: string) => string;
    readAll: string;
    archive: (notificationId: string) => string;
    archiveRead: string;
};

const state = reactive<InboxState>(emptyInbox());

let endpoints: InboxEndpoints | null = null;

function endpointsOrThrow(): InboxEndpoints {
    if (endpoints === null) {
        throw new Error('useNotificationInbox() has not been called yet.');
    }

    return endpoints;
}

let subscribedTo: string | null = null;

const channelFor = (userId: string): string =>
    `Konventix.Identity.Models.User.${userId}`;

/**
 * The request shape every inbox call shares. The URL is never a parameter
 * here: each caller hands `fetch()` one of the endpoints the bell took
 * from the Wayfinder routes, so what is fetched is always one of the
 * named routes and nothing a value could steer.
 */
function requestInit(method: 'get' | 'post'): RequestInit {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    return {
        method,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(method === 'post' && xsrf
                ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
                : {}),
        },
        credentials: 'same-origin',
    };
}

async function parseJson(response: Response): Promise<unknown> {
    if (!response.ok) {
        throw new Error(`Notification request failed: ${response.status}`);
    }

    return response.json();
}

/**
 * Tab-to-tab sync where there is no socket (the operator console host has no
 * Reverb key, #431): a tab that changed the inbox says so on a
 * `BroadcastChannel` and every other tab of the same account refetches. With
 * Reverb the server's `inbox.changed` push does this job.
 */
let tabChannel: BroadcastChannel | null = null;

function closeTabChannel(): void {
    tabChannel?.close();
    tabChannel = null;
}

function openTabChannel(userId: string): void {
    if (typeof BroadcastChannel === 'undefined') {
        return;
    }

    try {
        tabChannel = new BroadcastChannel(`konventix-inbox-${userId}`);
        tabChannel.onmessage = () => {
            bumpRevision(state);
            void loadFeed(userId);
        };
    } catch {
        tabChannel = null;
    }
}

function notifyOtherTabs(): void {
    try {
        tabChannel?.postMessage('changed');
    } catch {
        // A closed channel: the other tabs catch up on their next load.
    }
}

function unsubscribe(): void {
    closeTabChannel();

    if (subscribedTo === null) {
        return;
    }

    const channel = channelFor(subscribedTo);
    subscribedTo = null;

    try {
        echo().leave(channel);
    } catch {
        // Nothing to leave: Echo was never configured on this page, so the
        // subscription below never happened either.
    }
}

/**
 * The live half. Skipped outright without a key — a host without a brand
 * has no Reverb app to talk to — and guarded against `echo()` throwing, so
 * a page whose realtime is broken still shows the list the fetch brought.
 */
function subscribe(userId: string, reverbKey: string | null): void {
    if (reverbKey === null) {
        return;
    }

    try {
        echo()
            .private(channelFor(userId))
            .listen('.notification.received', (incoming: InboxNotification) => {
                receive(state, incoming);
            })
            // #315: another tab archived or unarchived — refetch the short
            // list and tell any open inbox page to reload.
            .listen('.inbox.changed', () => {
                bumpRevision(state);
                void loadFeed(userId);
            });
        subscribedTo = userId;
    } catch {
        // No push on this page; the fetched list stands and the next full
        // page load tries again.
    }
}

function loadFeed(userId: string): Promise<void> {
    retryFeed(state);

    // A browser fetch of a fixed same-origin Wayfinder route. The advanced
    // SAST analyzer traces the XSRF cookie from `requestInit()` into the
    // request headers and reports the call as a server-side request with a
    // user-controlled URL (v0.6.4, pipeline 1828); there is no server and
    // no URL a value could steer, so the finding is excluded on the
    // fetch lines and nowhere else. The tag is unscoped on purpose: the
    // analyzer (2.55.0) matched none of the rule ids its own report names
    // for this finding, and GitLab documents the ids as unstable.
    // gitlab-advanced-sast-exclude
    return fetch(endpointsOrThrow().feed, requestInit('get'))
        .then(parseJson)
        .then((data) => {
            // The account may have changed while the request was in flight.
            if (state.ownerId === userId) {
                applyFeed(
                    state,
                    data as {
                        unread: number;
                        notifications: InboxNotification[];
                    },
                );
            }
        })
        .catch(() => {
            // The bell is decoration on every page it renders on — a failed
            // fetch must never break the page around it. It is recorded,
            // though: `failed` is what turns "Loading…" into an error line
            // with a retry, instead of a spinner that never stops.
            if (state.ownerId === userId) {
                failFeed(state);
            }
        });
}

function follow(userId: string | null, reverbKey: string | null): void {
    // The SSR build renders the bell's markup and nothing else: no socket,
    // no fetch — the browser does both once it takes over.
    if (typeof window === 'undefined' || userId === state.ownerId) {
        return;
    }

    unsubscribe();
    Object.assign(state, emptyInbox(userId));

    if (userId === null) {
        return;
    }

    void loadFeed(userId);
    subscribe(userId, reverbKey);

    if (subscribedTo === null) {
        openTabChannel(userId);
    }
}

/** The "Retry" on the error line: the same fetch again, for the same account. */
function reload(): Promise<void> {
    if (state.ownerId === null) {
        return Promise.resolve();
    }

    return loadFeed(state.ownerId);
}

async function markRead(id: string): Promise<void> {
    if (!applyMarkRead(state, id)) {
        return;
    }

    try {
        // See the feed fetch above.
        // gitlab-advanced-sast-exclude
        await fetch(endpointsOrThrow().read(id), requestInit('post')).then(
            parseJson,
        );
        notifyOtherTabs();
    } catch {
        // Optimistically marked; the server state catches up on next load.
    }
}

async function markAllRead(): Promise<void> {
    applyMarkAllRead(state);

    try {
        // See the feed fetch above.
        // gitlab-advanced-sast-exclude
        await fetch(endpointsOrThrow().readAll, requestInit('post')).then(
            parseJson,
        );
        notifyOtherTabs();
    } catch {
        // See markRead.
    }
}

async function archive(id: string): Promise<void> {
    if (!applyArchive(state, id)) {
        return;
    }

    try {
        // See the feed fetch above.
        // gitlab-advanced-sast-exclude
        await fetch(endpointsOrThrow().archive(id), requestInit('post')).then(
            parseJson,
        );
    } catch {
        // The row was removed optimistically and the server kept it: ask the
        // server what the list really is, which puts the entry back.
        void reload();

        return;
    }

    notifyOtherTabs();

    // Without a socket nothing tells this tab the short list has a free slot
    // now (an older entry slides in); with one, the server's push does.
    if (subscribedTo === null) {
        await reload();
    }
}

/**
 * The server archives everything already read, including rows the short list
 * does not hold, so the list is refilled from the feed afterwards.
 */
async function archiveRead(): Promise<void> {
    applyArchiveRead(state);

    try {
        // See the feed fetch above.
        // gitlab-advanced-sast-exclude
        await fetch(endpointsOrThrow().archiveRead, requestInit('post')).then(
            parseJson,
        );
        notifyOtherTabs();
    } catch {
        // See archive.
    }

    await reload();
}

/** The inbox page watches this to refetch when another tab changed things. */
export function useInboxRevision() {
    return computed(() => state.revision);
}

/**
 * `userId` is the shared auth prop's id, `undefined` for a guest. Reactive
 * so the inbox tracks a sign-in or sign-out that happens without a full
 * page load. `reverbKey` is the shared `reverb.key` prop: the current
 * brand's Reverb app key, `null` where there is no brand (the operator
 * console host). It is read when the account changes, not watched — a key
 * changes with the host, and a host changes with a full page load.
 * `routes` are the inbox's URLs (`InboxEndpoints`).
 */
export function useNotificationInbox(
    userId: Ref<string | undefined>,
    reverbKey: Ref<string | null | undefined>,
    routes: InboxEndpoints,
) {
    endpoints = routes;

    watch(userId, (id) => follow(id ?? null, reverbKey.value ?? null), {
        immediate: true,
    });

    return {
        inbox: readonly(state),
        markRead,
        markAllRead,
        archive,
        archiveRead,
        reload,
    };
}
