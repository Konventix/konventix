import { echo } from '@laravel/echo-vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { PresenceDelta, PresenceLists } from './presence';
import { applyDelta } from './presence';
import { roomRequest, withQuery } from './request';

/**
 * A room page's — or the hub card's — presence heartbeat (spec A5, #352):
 * "this account is connected and looking here", every `BEAT_SECONDS`, and
 * "away" as soon as the tab is hidden. The answer carries the room's list,
 * the hub's visitors and the viewer's live state; between beats a
 * `presence.changed` delta on the room channel keeps the list current
 * without waiting for the next beat.
 *
 * **Three answers, three behaviours.** A 200 replaces the lists and hands
 * the live state to the wall (`onState`), which heals a lock or mute push
 * the socket dropped. A **404 or 403, or a 200 that says `leave`, means this
 * account may no longer read the room**: the beat stops for good and
 * `onGone` fires once, so the page can close the room. A **429** is the
 * server's throttle (6 a minute, `community-presence`), which tab flips can
 * use up: the list on screen stands, and for 30 s the beats a tab flip or a
 * reconnect would add wait (the 60 s interval carries on).
 *
 * **`scope: 'hub'`** is the hub card's: it beats "I am on /live" for the
 * event room, shows no list and subscribes to nothing, and leaves with
 * `?scope=hub` so it removes only its own hub entry.
 *
 * **The room channel is the wall's.** This only `listen`s and `stopListening`s
 * on it, and never `leave`s: the wall composable owns the subscription. A
 * re-subscription after a dropped socket triggers one immediate beat so the
 * lists are rebuilt from the server instead of from missed deltas; the first
 * subscription, which fires right after mount, does not.
 *
 * The beat is well inside `ConnectionState::ONLINE_SECONDS` (90), so an open
 * tab never decays to Away between two beats; a closed one ages out of the
 * list server-side even if the `leave` below never arrives.
 */
const BEAT_SECONDS = 60;

/** After a 429, beats other than the interval's own wait this long. */
const BACKOFF_MS = 30_000;

/** A `subscribed` within this long of a beat is the first subscription, not a reconnect. */
const RESYNC_AFTER_MS = 5_000;

export type PresenceEndpoints = {
    beat: string;
    leave: string;
};

export type PresenceOptions = {
    roomId: string;
    scope?: 'room' | 'hub';
    onState?: (state: Konventix.Community.Data.RoomLiveStateData) => void;
    onGone?: () => void;
};

type Person = Konventix.Community.Data.ShoutboxPresenceData;
type Heartbeat = Konventix.Community.Data.RoomHeartbeatData;

export function useRoomPresence(
    initial: Person[],
    endpoints: PresenceEndpoints,
    options: PresenceOptions,
) {
    const scope = options.scope ?? 'room';
    const presence = ref<Person[]>([...initial]);
    const hubVisitors = ref<Person[]>([]);

    let timer: ReturnType<typeof setInterval> | null = null;
    let gone = false;
    let lastBeatAt = 0;
    let listening = false;
    let backoffUntil = 0;

    const channelName = `community.room.${options.roomId}`;

    function stop(): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function leaveRoom(): void {
        gone = true;
        stop();
        options.onGone?.();
    }

    async function beat(): Promise<void> {
        if (gone) {
            return;
        }

        lastBeatAt = Date.now();

        const status =
            document.visibilityState === 'hidden' ? 'away' : 'online';

        try {
            // A browser fetch of a fixed same-origin Wayfinder route; see
            // `useRoomWall.ts`.
            // gitlab-advanced-sast-exclude
            const response = await fetch(
                endpoints.beat,
                roomRequest('post', { status, scope }),
            );

            if (response.status === 404 || response.status === 403) {
                leaveRoom();

                return;
            }

            // A 429 is the throttle: the list on screen stands and the
            // beats a tab flip or a reconnect would add wait a little.
            if (response.status === 429) {
                backoffUntil = Date.now() + BACKOFF_MS;

                return;
            }

            // Every other failure: the list on screen stands.
            if (!response.ok) {
                return;
            }

            const body = (await response.json()) as Heartbeat;

            if (body.leave) {
                leaveRoom();

                return;
            }

            if (scope === 'room') {
                presence.value = body.presence;
                hubVisitors.value = body.hub;
            }

            if (body.state) {
                options.onState?.(body.state);
            }
        } catch {
            // The list on screen stands until the next beat.
        }
    }

    function leave(): void {
        const url =
            scope === 'hub'
                ? withQuery(endpoints.leave, { scope: 'hub' })
                : endpoints.leave;

        // `keepalive`, so the request survives the page going away.
        // gitlab-advanced-sast-exclude
        void fetch(url, roomRequest('delete', undefined, true)).catch(
            () => undefined,
        );
    }

    const onDelta = (delta: PresenceDelta): void => {
        if (delta.roomId !== options.roomId) {
            return;
        }

        const next = applyDelta(
            { presence: presence.value, hub: hubVisitors.value },
            delta,
        ) satisfies PresenceLists;

        presence.value = next.presence;
        hubVisitors.value = next.hub;
    };

    const onSubscribed = (): void => {
        if (
            Date.now() - lastBeatAt > RESYNC_AFTER_MS &&
            Date.now() >= backoffUntil
        ) {
            void beat();
        }
    };

    const onVisibility = (): void => {
        if (Date.now() >= backoffUntil) {
            void beat();
        }
    };

    onMounted(() => {
        void beat();
        timer = setInterval(() => void beat(), BEAT_SECONDS * 1000);
        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('pagehide', leave);

        if (scope === 'room') {
            try {
                echo()
                    .private(channelName)
                    .subscribed(onSubscribed)
                    .listen('.presence.changed', onDelta);
                listening = true;
            } catch {
                // No realtime on this page; the beat still refreshes the list.
            }
        }
    });

    onBeforeUnmount(() => {
        stop();
        document.removeEventListener('visibilitychange', onVisibility);
        window.removeEventListener('pagehide', leave);

        if (listening) {
            try {
                echo()
                    .private(channelName)
                    .stopListening('.presence.changed', onDelta);
            } catch {
                // Nothing to stop.
            }
        }

        if (!gone) {
            leave();
        }
    });

    return { presence, hubVisitors, beatNow: beat };
}
