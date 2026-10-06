import { usePage } from '@inertiajs/vue3';
import { echo } from '@laravel/echo-vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import type { MuteEvent, RoomStateEvent } from './liveState';
import {
    announcementOf,
    muteSentence,
    noticeSentence,
    secondsUntil,
} from './liveState';
import { createReadMarker } from './readMarker';
import { roomRequest, withQuery } from './request';
import type { PendingLine, WallEntry, WallLine, WallTombstone } from './wall';
import {
    isTombstone,
    mergeAll,
    newestId,
    oldestId,
    remove,
    upsert,
} from './wall';

export { roomRequest };

/** How many live announcements the screen-reader region keeps. */
const MAX_ANNOUNCEMENTS = 3;

/**
 * The live half of a room's wall (design §8, spec A6), shared by the hub
 * card and `RoomWall` (the event room page, the competition and match
 * panels): the private room channel, the reconciliation after a
 * dropped socket, the optimistic compose box and the refusal countdown.
 *
 * **The channel is the notification bell's path** (`useNotificationInbox`):
 * `echo().private(…)` on the brand's Reverb app, guarded so a page whose
 * realtime is broken still shows the lines it was rendered with.
 *
 * **A dropped socket must not freeze the wall silently (#340).** Every time
 * the room channel reports `subscribed` — the first subscription, which
 * catches what was posted between the server render and the subscription
 * even when the socket itself was already open (the bell opens it on every
 * page), and every re-subscription pusher makes after a reconnect — the wall
 * asks for everything after the newest line it holds, plus every removal
 * since its last answer (`syncedAt`), so a line it already showed does not
 * survive a removal it missed. Removals come back in the broadcast's own
 * tombstone shape. A mount onto a channel another holder already subscribed
 * catches up once by itself, since `subscribed` will not fire again for it.
 * Overlapping requests for a catch-up collapse into one run plus at most one
 * follow-up.
 *
 * **`pushState` names what used to be silent.** `echo()` itself throwing (no
 * usable Reverb key), a `pusher:subscription_error`, or ten seconds with no
 * `subscribed` at all each flip it to `'down'` and start a 15 s poll —
 * `catchUp()` while the tab is visible — instead of leaving the wall frozen
 * until a reload; a page with no Reverb key on it at all (`page.props.reverb
 * .key` empty) starts `'down'` outright. `subscribed` firing later, the
 * first time or on any reconnect, flips it back to `'up'` and stops the
 * poll. The caller renders a muted line under the wall while it reads
 * `'down'`.
 *
 * **Optimistic, then reconciled** (design §8): a sent line shows at once as
 * pending; the server's answer replaces it with the real line, the
 * broadcast of the same id changes nothing further, and a refusal rolls it
 * back with a toast. The sentence of a refusal is the server's
 * (`ShoutboxWriteException`); this file only reads the fields next to it.
 *
 * The URLs are handed in: the hub card may not import a route helper
 * (`tests/Feature/HubComponentBoundaryTest.php`), so the card takes them from
 * its payload and the room page from Wayfinder.
 *
 * **Only lines that arrive live are announced (#324).** `liveAnnouncement`
 * holds the sentence for the newest line that came in by broadcast and was
 * not on screen yet; the page the wall opened with, a catch-up batch, an
 * upward page and the viewer's own lines never land there. `announcements`
 * is the same, plus live state changes (a lock, a mute), as the few newest
 * messages with ids: the caller renders them in `LiveAnnouncer`, the one
 * `aria-live` region, and the list itself is not live.
 *
 * **Room state is pushed (#352).** `room.locked|unlocked|closed|reopened` on
 * the room channel carry the refusal now in force (`notice`, never a
 * sentence) and `room.mute.changed` on the viewer's own user channel — the
 * bell's channel, listened to but never left from here — carries the mute;
 * the heartbeat's state (`applyServerState`) heals a push the socket
 * dropped. A hold remembers its cause, so an unlock never releases a mute
 * and a lifted mute never releases a lock, and a lift says "you can post
 * again" only when the compose box really reopened. `options.readOnly` (a
 * finished match or competition) ignores the pushes — the viewer cannot lift
 * that from the room — but not the heartbeat, so a match announced again
 * reopens within one beat.
 *
 * **Read markers (spec A7.1).** With a `read` endpoint, `markSeen()` marks
 * the newest line that is not a tombstone as read — only while the tab is
 * visible, at most one write per 10 s (`readMarker.ts`); the caller calls it
 * only while the wall is on screen. Unmounting flushes what is pending.
 *
 * **The desk has no room channel** (spec A7.2): with `subscribe: false` the
 * wall starts `'down'` — the 15 s poll runs from the first moment — and
 * `catchUp()` is returned for the desk inbox's pings to call.
 */
export type RoomWallEndpoints = {
    messages: string;
    post: string;
    /** `community.rooms.read`; absent where nothing tracks reading (the event shoutbox). */
    read?: string;
};

export type RoomWallOptions = {
    /** The sentence a screen reader hears for a line that arrives live. */
    announce?: (line: WallLine) => string;
    /** Whose lines are never announced; the signed-in account by default. */
    viewerId?: string;
    /**
     * The room's subject no longer takes lines (a finished match). A state
     * push must not open it; the heartbeat, which reports the subject's
     * state itself, does.
     */
    readOnly?: boolean;
    /**
     * Join the room's private channel (default). The console's desk panel
     * passes `false`: the admin host cannot join a brand app's channels, so
     * the wall polls from the start and the inbox's pings call `catchUp()`.
     */
    subscribe?: boolean;
};

/**
 * The sentence for a spoken line: "name: body", and for a line from the
 * game server "name said in the game: body", so a listener knows it did not
 * come from the wall. `RoomWall` adds the system lines' own sentences.
 */
export function announceLine(line: WallLine): string {
    return announcementOf(line, '') ?? '';
}

type Feed = Konventix.Community.Data.ShoutboxFeedData;

/** What a refused post answers with — see `ShoutboxWriteException::toJsonResponse()`. */
type Refusal = {
    message?: string;
    errors?: Record<string, string[] | undefined>;
    cause?: Konventix.Community.Enums.ShoutboxRefusal;
    retryAfterSeconds?: number | null;
};

/** Refusals that hold for a while, rather than being about this one line. */
const HOLDING: ReadonlyArray<Konventix.Community.Enums.ShoutboxRefusal> = [
    'muted',
    'too_many_messages',
    'room_locked',
    'room_closed',
    'read_only',
];

type Cause = Konventix.Community.Enums.ShoutboxRefusal;

/** The smallest ULID: "everything" for a wall that held nothing yet. */
const FIRST_ULID = '00000000000000000000000000';

/** A catch-up that keeps finding more stops here and waits for the next reconnect. */
const MAX_CATCH_UP_PAGES = 10;

/** How long a fresh subscription has to confirm before the wall assumes the push is down (#340). */
const SUBSCRIBE_GRACE_MS = 10_000;

/** How often the wall polls for missed lines while the push is down (#340). */
const POLL_INTERVAL_MS = 15_000;

/** Whether the room's private channel is delivering broadcasts right now. */
export type PushState = 'up' | 'down';

/**
 * Channels are shared per page: the card and the room are never mounted
 * together today, but Inertia may mount the next page before it unmounts
 * the last one, and `echo().leave()` would then close the channel under the
 * new page's feet. Counting holders makes the last one out the one that
 * leaves.
 */
const holders = new Map<string, number>();

function channelFor(roomId: string): string {
    return `community.room.${roomId}`;
}

export function useRoomWall(
    wall: Konventix.Community.Data.ShoutboxWallData,
    endpoints: RoomWallEndpoints,
    options: RoomWallOptions = {},
) {
    const page = usePage();
    const auth = page.props.auth as { user?: { id?: unknown } | null } | null;
    const viewerId =
        options.viewerId ??
        (auth?.user?.id === undefined || auth.user.id === null
            ? null
            : String(auth.user.id));

    const entries = ref<WallEntry[]>([...wall.lines]);
    const pending = ref<PendingLine[]>([]);
    const hasOlder = ref(wall.hasOlder);
    const loadingOlder = ref(false);

    /** The sentence under the compose box; the viewer's mute when the page opened. */
    const refusal = ref<string | null>(wall.mute);
    /** Whether the compose box is held shut by a refusal that lasts. */
    const held = ref(wall.mute !== null);
    /** Seconds until a timed hold lifts; null while none is counting. */
    const remaining = ref<number | null>(wall.retryAfterSeconds);

    /**
     * The room's own notice (locked, closed, read-only): the page's first
     * answer, then every pushed change and every heartbeat's state (#352).
     */
    const notice = ref<string | null>(wall.notice);

    /**
     * What a screen reader hears: lines that arrive over the socket and live
     * state changes — never a catch-up batch and never the viewer's own line
     * (#324). Rendered by `LiveAnnouncer`, not by the list.
     */
    const announcements = ref<Array<{ id: number; text: string }>>([]);
    let announced = 0;

    /** Which refusal holds the compose box shut, so a lift releases only its own hold. */
    let holdCause: Cause | null = wall.mute !== null ? 'muted' : null;

    /** The viewer's own user channel — the notification bell's. */
    const userChannel = `Konventix.Identity.Models.User.${viewerId ?? ''}`;
    let listeningForMute = false;

    /**
     * The client fallback (#340): a dropped socket must not freeze the wall
     * silently. This flips to `'down'` on a channel error, when `subscribed`
     * never fires within the grace window, or when the page carries no
     * Reverb key at all, and back to `'up'` once `subscribed` fires — the
     * first subscription or any later reconnect.
     */
    const pushState = ref<PushState>('up');

    let pollTimer: ReturnType<typeof setInterval> | null = null;
    let subscribeTimeout: ReturnType<typeof setTimeout> | null = null;
    let countdown: ReturnType<typeof setInterval> | null = null;
    let sequence = 0;

    const canWrite = computed(() => notice.value === null && !held.value);

    function stopCountdown(): void {
        if (countdown !== null) {
            clearInterval(countdown);
            countdown = null;
        }
    }

    function hold(seconds: number | null, cause: Cause | null = null): void {
        stopCountdown();
        held.value = true;
        remaining.value = seconds;
        holdCause = cause;

        if (seconds === null) {
            return;
        }

        countdown = setInterval(() => {
            remaining.value = Math.max(0, (remaining.value ?? 0) - 1);

            if (remaining.value === 0) {
                lift();
            }
        }, 1000);
    }

    function lift(): void {
        stopCountdown();
        held.value = false;
        remaining.value = null;
        refusal.value = null;
        holdCause = null;
    }

    /**
     * Lifts the hold only when it is one of `causes`: an unlock must not
     * release a mute, and a lifted mute must not release a lock.
     */
    function release(causes: ReadonlyArray<Cause>): void {
        if (holdCause !== null && causes.includes(holdCause)) {
            lift();
        }
    }

    function refuse(body: Refusal | null): void {
        const message =
            body?.errors?.body?.[0] ??
            body?.message ??
            trans('Your message could not be sent.');

        refusal.value = message;
        toast.error(message);

        if (body?.cause !== undefined && HOLDING.includes(body.cause)) {
            hold(body.retryAfterSeconds ?? null, body.cause);
        }
    }

    /**
     * Sends one line. Resolves false when it did not land, so the compose
     * box can hand the text back rather than lose it.
     */
    async function post(text: string): Promise<boolean> {
        const body = text.trim();

        if (body === '' || !canWrite.value) {
            return false;
        }

        const key = `pending-${++sequence}`;
        pending.value = [...pending.value, { key, body }];

        try {
            // A browser fetch of a same-origin route the server handed over;
            // nothing a value typed here could steer. See the bell's note on
            // the advanced SAST analyzer, which reports this shape.
            // gitlab-advanced-sast-exclude
            const response = await fetch(
                endpoints.post,
                roomRequest('post', { body }),
            );
            const payload: unknown = await response.json().catch(() => null);

            if (!response.ok) {
                refuse(payload as Refusal | null);

                return false;
            }

            entries.value = upsert(entries.value, payload as WallLine);
            refusal.value = null;

            return true;
        } catch {
            refuse(null);

            return false;
        } finally {
            pending.value = pending.value.filter((line) => line.key !== key);
        }
    }

    async function fetchFeed(query: Record<string, string>): Promise<Feed> {
        // See `post()` above.
        // gitlab-advanced-sast-exclude
        const response = await fetch(
            withQuery(endpoints.messages, query),
            roomRequest('get'),
        );

        if (!response.ok) {
            throw new Error(`Shoutbox feed failed: ${response.status}`);
        }

        return (await response.json()) as Feed;
    }

    /** The server's instant for the last answer — what `since` asks from. */
    let syncedAt = wall.syncedAt;
    let catchingUp = false;
    let catchUpAgain = false;

    /**
     * Everything since the newest line held, and every removal since the
     * last answer. The first page's `syncedAt` becomes the next `since`:
     * later pages only carry newer lines, and a removal they report again
     * is applied twice to no effect.
     */
    async function runCatchUp(): Promise<void> {
        const since = syncedAt;
        let nextSyncedAt: string | null = null;

        for (let pageCount = 0; pageCount < MAX_CATCH_UP_PAGES; pageCount++) {
            const feed = await fetchFeed({
                after: newestId(entries.value) ?? FIRST_ULID,
                since,
            });

            nextSyncedAt ??= feed.syncedAt;
            entries.value = feed.removed.reduce(
                remove,
                mergeAll(entries.value, feed.lines),
            );

            if (!feed.hasMore) {
                break;
            }
        }

        if (nextSyncedAt !== null) {
            syncedAt = nextSyncedAt;
        }
    }

    async function catchUp(): Promise<void> {
        if (catchingUp) {
            catchUpAgain = true;

            return;
        }

        catchingUp = true;

        try {
            do {
                catchUpAgain = false;
                await runCatchUp();
            } while (catchUpAgain);
        } catch {
            // The lines already on screen stand; the next subscription asks again.
        } finally {
            catchingUp = false;
        }
    }

    /** One page above the oldest line held — scrolling upward. */
    async function loadOlder(): Promise<void> {
        const before = oldestId(entries.value);

        if (!hasOlder.value || loadingOlder.value || before === null) {
            return;
        }

        loadingOlder.value = true;

        try {
            const feed = await fetchFeed({ before });
            entries.value = mergeAll(entries.value, feed.lines);
            hasOlder.value = feed.hasMore;
        } catch {
            toast.error(trans('Older messages could not be loaded.'));
        } finally {
            loadingOlder.value = false;
        }
    }

    /** False once unmounted: a shared channel keeps this callback. */
    let active = true;

    /**
     * #324: the sentence for the newest line that arrived **live** — by
     * broadcast and not already on screen, and not the viewer's own. See
     * the docblock above.
     */
    const liveAnnouncement = ref('');

    /**
     * A live region speaks only when its text changes, so a sentence equal
     * to the one before it (two "gg" in a row) alternates a trailing
     * no-break space, which a screen reader does not read out.
     */
    function announceLive(sentence: string): void {
        liveAnnouncement.value =
            sentence !== '' && sentence === liveAnnouncement.value
                ? `${sentence}\u00A0`
                : sentence;
    }

    /** One sentence for the live region: the newest few, each with its own id. */
    function announce(text: string): void {
        if (text === '') {
            return;
        }

        announcements.value = [
            ...announcements.value,
            { id: ++announced, text },
        ].slice(-MAX_ANNOUNCEMENTS);
    }

    const marker =
        endpoints.read === undefined
            ? null
            : createReadMarker((messageId) => {
                  // A browser fetch of a same-origin route the server handed
                  // over; see `post()` above.
                  // gitlab-advanced-sast-exclude
                  void fetch(
                      endpoints.read as string,
                      roomRequest('post', { message: messageId }),
                  ).catch(() => undefined);
              });

    /** The newest line a reader can have read: a removed one is not in the room any more. */
    function newestLineId(): string | null {
        for (let index = entries.value.length - 1; index >= 0; index--) {
            const entry = entries.value[index];

            if (entry !== undefined && !isTombstone(entry)) {
                return entry.id;
            }
        }

        return null;
    }

    /** Spec A7.1: the newest line counts as read only while the tab is visible. */
    function markSeen(): void {
        const id = newestLineId();

        if (
            marker !== null &&
            active &&
            id !== null &&
            document.visibilityState === 'visible'
        ) {
            marker.seen(id);
        }
    }

    const onPosted = (line: WallLine): void => {
        const known = entries.value.some((entry) => entry.id === line.id);
        entries.value = upsert(entries.value, line);

        if (
            active &&
            !known &&
            !isTombstone(line) &&
            (viewerId === null || line.authorUserId !== viewerId)
        ) {
            const sentence = (options.announce ?? announceLine)(line);

            announceLive(sentence);
            announce(sentence);
        }
    };

    /**
     * What a screen reader hears after a hold was lifted: that the viewer
     * can post again only when the compose box actually reopened, otherwise
     * the sentence still in force — another hold's, a lock's, a mute's.
     */
    function announceWritability(): void {
        if (canWrite.value) {
            announce(trans('You can post here again.'));

            return;
        }

        announce(notice.value ?? (held.value ? (refusal.value ?? '') : ''));
    }

    /** `room.locked|unlocked|closed|reopened` (#352). */
    const onRoomState = (event: RoomStateEvent): void => {
        // A finished match stays read-only whatever happens to the lock; the
        // heartbeat is what reopens it (`applyServerState`).
        if (!active || event.roomId !== wall.roomId || options.readOnly) {
            return;
        }

        const sentence = noticeSentence(event.notice);

        notice.value = sentence;

        if (sentence === null) {
            release(['room_locked', 'room_closed']);
            announceWritability();

            return;
        }

        announce(sentence);
    };

    /** `room.mute.changed` on the viewer's own user channel (#324). */
    const onMute = (event: MuteEvent): void => {
        if (!active || event.roomId !== wall.roomId) {
            return;
        }

        if (!event.muted) {
            release(['muted']);
            announceWritability();

            return;
        }

        const seconds = secondsUntil(event.expiresAt, Date.now());
        const sentence = muteSentence(event.reason ?? '', seconds);

        refusal.value = sentence;
        hold(seconds, 'muted');
        announce(sentence);
    };

    /**
     * What the heartbeat says is true right now (`RoomHeartbeatData::$state`).
     * A push the socket dropped is healed here within a beat. A running mute
     * countdown is left alone, so a beat does not restart it. Nothing is
     * announced: the beat tells the wall what it missed, not what happened.
     * A read-only wall (a finished match) skips the pushes but not this: a
     * match announced again clears `subject_closed_at`, the beat carries no
     * notice, and the compose box reopens within one beat.
     */
    function applyServerState(
        state: Konventix.Community.Data.RoomLiveStateData,
    ): void {
        notice.value = state.notice;

        if (state.notice === null) {
            release(['room_locked', 'room_closed']);
        }

        if (state.mute === null) {
            release(['muted']);
        } else if (holdCause !== 'muted') {
            refusal.value = state.mute;
            hold(state.retryAfterSeconds, 'muted');
        }
    }

    const onRemoved = (tombstone: WallTombstone): void => {
        entries.value = remove(entries.value, tombstone);
    };

    function stopPolling(): void {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    /** `catchUp()` every 15 s while the push is down and the tab is visible. */
    function startPolling(): void {
        if (pollTimer !== null) {
            return;
        }

        pollTimer = setInterval(() => {
            if (
                pushState.value !== 'up' &&
                document.visibilityState === 'visible'
            ) {
                void catchUp();
            }
        }, POLL_INTERVAL_MS);
    }

    function clearSubscribeTimeout(): void {
        if (subscribeTimeout !== null) {
            clearTimeout(subscribeTimeout);
            subscribeTimeout = null;
        }
    }

    /**
     * A channel error, a subscription that never confirmed within the grace
     * window, or no Reverb key at all. `warn` is false only for the last
     * case — there is nothing wrong to report, the page simply has no push
     * to try.
     */
    function goDown(warn: boolean): void {
        clearSubscribeTimeout();

        if (pushState.value !== 'down') {
            pushState.value = 'down';

            if (warn) {
                console.warn(
                    'Shoutbox: the live channel is down; polling for new lines instead.',
                );
            }
        }

        startPolling();
    }

    function goUp(): void {
        clearSubscribeTimeout();
        pushState.value = 'up';
        stopPolling();
    }

    const onSubscribed = (): void => {
        if (active) {
            goUp();
            void catchUp();
        }
    };

    let subscribed = false;

    onMounted(() => {
        if (remaining.value !== null) {
            hold(remaining.value, 'muted');
        }

        const reverb = page.props.reverb as { key?: string | null } | undefined;

        if (options.subscribe === false) {
            // The desk (spec A7.2): no room channel and no mute channel — the
            // poll carries the wall, and the inbox's pings call `catchUp()`.
            goDown(false);

            return;
        }

        if (!reverb?.key) {
            // No brand Reverb app on this page (#340): there is nothing to
            // subscribe to, but the reader still deserves fresh lines.
            goDown(false);

            return;
        }

        const name = channelFor(wall.roomId);

        const alreadyHeld = (holders.get(name) ?? 0) > 0;

        try {
            echo()
                .private(name)
                .subscribed(onSubscribed)
                .error(() => {
                    if (active) {
                        goDown(true);
                    }
                })
                .listen('.shoutbox.message.posted', onPosted)
                .listen('.shoutbox.message.removed', onRemoved)
                .listen('.room.locked', onRoomState)
                .listen('.room.unlocked', onRoomState)
                .listen('.room.closed', onRoomState)
                .listen('.room.reopened', onRoomState);
            holders.set(name, (holders.get(name) ?? 0) + 1);
            subscribed = true;

            // A holder that finds the channel already subscribed never sees
            // `subscribed` fire again for it — nothing to time out.
            if (!alreadyHeld) {
                // Reaching this callback at all means `subscribed` did not
                // fire in time: `goUp()` clears this timer the moment it does.
                subscribeTimeout = setTimeout(() => {
                    subscribeTimeout = null;

                    if (active) {
                        goDown(true);
                    }
                }, SUBSCRIBE_GRACE_MS);
            }
        } catch (error) {
            // `echo()` itself throws when Echo was never configured with a
            // usable key (#340) — no push on this page, so poll instead of
            // freezing silently.
            console.error('Shoutbox: realtime unavailable', error);
            goDown(true);
        }

        // The viewer's own user channel — the notification bell's. Only
        // `listen`/`stopListening` here, never `leave`: the bell owns it.
        if (viewerId !== null && viewerId !== '') {
            try {
                echo()
                    .private(userChannel)
                    .listen('.room.mute.changed', onMute);
                listeningForMute = true;
            } catch {
                // No realtime on this page; the heartbeat's state still lands.
            }
        }

        if (alreadyHeld) {
            void catchUp();
        }
    });

    onBeforeUnmount(() => {
        marker?.flush();
        marker?.dispose();
        active = false;
        stopCountdown();
        stopPolling();
        clearSubscribeTimeout();

        if (listeningForMute) {
            try {
                echo()
                    .private(userChannel)
                    .stopListening('.room.mute.changed', onMute);
            } catch {
                // Nothing to stop.
            }
        }

        if (!subscribed) {
            return;
        }

        const name = channelFor(wall.roomId);
        const left = (holders.get(name) ?? 1) - 1;

        try {
            if (left <= 0) {
                holders.delete(name);
                echo().leave(name);
            } else {
                holders.set(name, left);
                echo()
                    .private(name)
                    .stopListening('.shoutbox.message.posted', onPosted)
                    .stopListening('.shoutbox.message.removed', onRemoved)
                    .stopListening('.room.locked', onRoomState)
                    .stopListening('.room.unlocked', onRoomState)
                    .stopListening('.room.closed', onRoomState)
                    .stopListening('.room.reopened', onRoomState);
            }
        } catch {
            // Nothing to leave.
        }
    });

    return {
        entries,
        pending,
        hasOlder,
        loadingOlder,
        refusal,
        remaining,
        canWrite,
        notice,
        pushState,
        post,
        loadOlder,
        catchUp,
        liveAnnouncement,
        announcements,
        applyServerState,
        markSeen,
    };
}
