import { computed, ref, watch } from 'vue';
import { applyPresenceEntry } from './evaluate';
import type { EventDay, LocalState, ReentryPolicy } from './evaluate';
import { createGeneration } from './generation';
import type { BadgeHandouts } from './handout';
import {
    afterUnwiped,
    guardDevice,
    parsePairFragment,
    revocationAction,
    stripPairFragment,
    wipeIfRejectedIsCurrent as realWipeIfRejectedIsCurrent,
} from './pairing';
import { flush as queueFlush, idbPort, pendingItems } from './queue';
import type { FlushOutcome, QueuePort } from './queue';
import { createSerial, skipSuperseded } from './serial';
import { stationLine } from './station';
import {
    allConditions,
    allDeltaEntries,
    getDeviceToken as realGetDeviceToken,
    deleteDeltaEntryIfKind,
    getState,
    putConditions,
    putDeltaEntry,
    putState,
    setDeviceToken,
    wipeAll,
} from './store';
import type { DoorCondition } from './store';
import { DeviceRejectedError, EntranceApi, isStale } from './sync';
import type { DeltaResponse, DeviceContext } from './sync';
import type { SigningKey } from './token';

/**
 * The door client's session (ADR-0033): the device token, the cached feed, the
 * sync timers, the generation that makes a wipe safe, and the one serialised
 * upload. Everything visible to the screens hangs off it; the scan pipeline
 * (`useScanPipeline`) and later slices plug in through the hooks below and
 * never edit this core.
 *
 * Three things it deliberately does NOT do:
 * - show a holder's name: the delta is PII-free by design, so the device has
 *   no name to show and must not acquire one; the verdict shows the ticket
 *   reference, never a name. Since ADR-0066 it does show what this admission
 *   owes at the door — "Document check — Student ID" — which is a label
 *   beside an opaque id and still says nothing about a person (spec §11);
 * - take payment: ADR-0018 keeps door payment a Commerce point-of-sale
 *   operation that requires connectivity, on its own separately authorized
 *   screen;
 * - stop when the feed is stale: it degrades to signature-only and says so,
 *   because a closed door ruins an event.
 */

/** The parts of the outside world a test replaces; production uses the defaults. */
export type DoorSessionEnv = {
    getDeviceToken: () => Promise<string | null>;
    /** Wipes the device only when `rejectedToken` is still the stored token. */
    wipeIfRejectedIsCurrent: (rejectedToken: string) => Promise<boolean>;
    origin: () => string;
    /** Empties every local store; the "Reset device" path. */
    wipeAll: () => Promise<void>;
};

/** One delta entry as the server sends it. */
export type DeltaEntry = DeltaResponse['entries'][number];

export function useDoorSession(env: Partial<DoorSessionEnv> = {}) {
    const readStoredToken = env.getDeviceToken ?? realGetDeviceToken;
    const wipeIfCurrent =
        env.wipeIfRejectedIsCurrent ??
        ((token: string) => realWipeIfRejectedIsCurrent(token));
    const origin = env.origin ?? (() => window.location.origin);
    const wipeEverything = env.wipeAll ?? wipeAll;

    /**
     * Pairing state (entrance PWA design §6.1). The token lives in IndexedDB
     * and is loaded by `hydrate()`; `context` (event, checkpoint, device
     * label) comes from the delta, never from the operator. `ready` keeps the
     * pairing screen from flashing while IndexedDB is still being read.
     */
    const ready = ref(false);
    const deviceToken = ref<string | null>(null);
    const context = ref<DeviceContext | null>(null);
    const eventId = ref('');
    const revokedNotice = ref(false);
    const unreachable = ref(false);
    const invalidLink = ref(false);
    const pairFailed = ref(false);
    const syncFailed = ref(false);
    /** Bumped by every reset and pairing, so a pass in flight cannot write back. */
    const generation = createGeneration();

    const keys = ref<SigningKey[]>([]);
    const days = ref<EventDay[]>([]);
    const reentryPolicy = ref<ReentryPolicy>('unlimited');
    const revoked = ref<Set<string>>(new Set());
    const crewAdmissions = ref<Set<string>>(new Set());
    /** What the guest gets after the scan, per ticket type (#759); null until the brand set badge rules. */
    const badgeHandouts = ref<BadgeHandouts | null>(null);
    const checkedIn = ref<Set<string>>(new Set());
    /**
     * The document checks per admission, from the feed's `entry_conditions`
     * entries (ADR-0066 §6.4).
     */
    const conditionsByAdmission = ref<Map<string, DoorCondition[]>>(new Map());
    const cursor = ref(0);
    const pollSeconds = ref(30);
    const staleAfterSeconds = ref(900);
    const lastSyncedAt = ref<Date | null>(null);
    const now = ref(new Date());
    const online = ref(
        typeof navigator === 'undefined' ? true : navigator.onLine,
    );
    const pendingCount = ref(0);

    const eventName = computed(() => context.value?.event.name ?? '');
    const checkpointName = computed(() => context.value?.checkpoint.name ?? '');
    /** "Station: Einlass Nord (Check-in)" — where the checkpoint stands on the plan, or null. */
    const stationLabel = computed(() =>
        stationLine(context.value?.checkpoint.station),
    );
    const stale = computed(() =>
        isStale(lastSyncedAt.value, staleAfterSeconds.value, now.value),
    );
    const syncState = computed<'synced' | 'signature_only' | 'offline'>(() =>
        syncFailed.value || !online.value
            ? 'offline'
            : stale.value
              ? 'signature_only'
              : 'synced',
    );

    let stopped = false;
    let timer: number | undefined;
    let clock: number | undefined;

    const api = computed(
        () => new EntranceApi(origin(), deviceToken.value ?? ''),
    );

    // Extension hooks: a later slice registers here instead of editing the
    // core, so each of its refs is reset, hydrated and fed by the same code
    // paths that already protect the rest.
    const resetHooks: Array<() => void> = [];
    const hydrateHooks: Array<() => Promise<void>> = [];
    const deltaEntryHooks: Array<
        (entry: DeltaEntry, superseded: () => boolean) => Promise<void>
    > = [];
    const deltaHooks: Array<
        (delta: DeltaResponse, superseded: () => boolean) => Promise<void>
    > = [];
    const flushedHooks: Array<(outcome: FlushOutcome) => void> = [];

    /**
     * Runs when the device is reset to pairing and when a hydrate starts
     * (whatever a window showed belonged to the old pairing). Synchronous:
     * a reset must not leave a window in which old data is on screen.
     */
    function onReset(fn: () => void): void {
        resetHooks.push(fn);
    }

    /**
     * Runs during `hydrate()`, after the core stores are loaded and before
     * `pendingCount` is read, so a hook that changes what is buffered is
     * counted.
     */
    function onHydrate(fn: () => Promise<void>): void {
        hydrateHooks.push(fn);
    }

    /**
     * Runs for every delta entry of a sync pass, after the core has handled
     * it. Persist with the pass's `superseded()` guard: once it returns true
     * the device was wiped or re-paired and nothing may be written back.
     */
    function onDeltaEntry(
        fn: (entry: DeltaEntry, superseded: () => boolean) => Promise<void>,
    ): void {
        deltaEntryHooks.push(fn);
    }

    /**
     * Runs once per successful delta fetch, after its entries and the core
     * fields are applied and persisted, for state the delta carries beside its
     * entries (`crew`, `door_checks`). Persist only while `superseded()` is
     * false.
     */
    function onDelta(
        fn: (delta: DeltaResponse, superseded: () => boolean) => Promise<void>,
    ): void {
        deltaHooks.push(fn);
    }

    /**
     * Runs after a completed upload with what the server said, once the
     * generation is checked (the scan pipeline merges rejected-afterwards).
     */
    function onFlushed(fn: (outcome: FlushOutcome) => void): void {
        flushedHooks.push(fn);
    }

    /**
     * A throwing hook is logged and skipped: one slice's bug must not skip
     * the rest of a wipe or of the flush bookkeeping.
     */
    async function runHook(work: () => void | Promise<void>): Promise<void> {
        try {
            await work();
        } catch (error) {
            console.error(error);
        }
    }

    function runResetHooks(): void {
        for (const hook of resetHooks) {
            try {
                hook();
            } catch (error) {
                console.error(error);
            }
        }
    }

    function localState(): LocalState {
        return {
            eventId: eventId.value,
            keys: keys.value,
            days: days.value,
            reentryPolicy: reentryPolicy.value,
            revoked: revoked.value,
            checkedIn: checkedIn.value,
            crewAdmissions: crewAdmissions.value,
        };
    }

    async function hydrate(): Promise<void> {
        // Also the path that follows another window's pairing: whatever this
        // window had on screen belonged to the old pairing.
        runResetHooks();

        deviceToken.value = await readStoredToken();
        context.value = (await getState<DeviceContext>('context')) ?? null;
        eventId.value = context.value?.event.id ?? '';
        keys.value = (await getState<SigningKey[]>('keys')) ?? [];
        days.value = (await getState<EventDay[]>('days')) ?? [];
        reentryPolicy.value =
            (await getState<ReentryPolicy>('reentry_policy')) ?? 'unlimited';
        crewAdmissions.value = new Set(
            (await getState<string[]>('crew_admissions')) ?? [],
        );
        badgeHandouts.value =
            (await getState<BadgeHandouts | null>('badge_handouts')) ?? null;
        cursor.value = (await getState<number>('cursor')) ?? 0;
        pollSeconds.value = (await getState<number>('poll_seconds')) ?? 30;
        staleAfterSeconds.value =
            (await getState<number>('stale_after_seconds')) ?? 900;

        const syncedAt = await getState<string>('last_synced_at');
        lastSyncedAt.value = syncedAt === undefined ? null : new Date(syncedAt);

        const entries = await allDeltaEntries();
        revoked.value = new Set(
            entries
                .filter((e) => e.kind === 'revoked')
                .map((e) => e.admission_id),
        );
        checkedIn.value = new Set(
            entries
                .filter((e) => e.kind === 'checked_in')
                .map((e) => e.admission_id),
        );

        conditionsByAdmission.value = new Map(
            (await allConditions()).map((row) => [
                row.admission_id,
                row.conditions,
            ]),
        );

        for (const hook of hydrateHooks) {
            await runHook(hook);
        }

        pendingCount.value = (await pendingItems()).length;
    }

    /**
     * Runs network work for the paired device. A 401 from any endpoint wipes
     * this device and returns it to the pairing screen with a "revoked"
     * notice; unsynced scans are lost by design (the console log keeps what
     * did sync).
     */
    async function guarded(work: () => Promise<void>): Promise<void> {
        try {
            // guardDevice hands a rejection to `handleRevoked`: wipe, then reset.
            await guardDevice(work, handleRevoked);
        } catch {
            // Callers fire this without awaiting; a failed wipe or an unexpected
            // error must not become an unhandled rejection.
        }
    }

    /** Forgets everything in memory too, so nothing of the old device is shown. */
    function resetToPairing(wasRevoked: boolean): void {
        generation.bump();
        deviceToken.value = null;
        context.value = null;
        eventId.value = '';
        keys.value = [];
        days.value = [];
        reentryPolicy.value = 'unlimited';
        crewAdmissions.value = new Set();
        badgeHandouts.value = null;
        revoked.value = new Set();
        checkedIn.value = new Set();
        conditionsByAdmission.value = new Map();
        cursor.value = 0;
        lastSyncedAt.value = null;
        pendingCount.value = 0;
        unreachable.value = false;
        revokedNotice.value = wasRevoked;
        // The in-memory half of what the wipe emptied that other parts own
        // (the scan pipeline's verdict, checks, rejected list ...): every
        // later ref registers its reset with `onReset`, nothing of the old
        // device may survive a wipe.
        runResetHooks();
        syncFailed.value = false;
    }

    /**
     * The wipe-and-show-pairing path for callers that see a rejection outside
     * `guarded()` (the search sheet's `device-rejected` event in Task 4.6).
     * Pass the token the rejected request carried
     * (`DeviceRejectedError.token`). Only when it is still the stored token is
     * this device wiped, with the "revoked" notice. If another window has
     * paired a newer token since, nothing is wiped: this instance drops what
     * it holds in memory and follows the stored pairing. Later slices call
     * this, they do not duplicate it.
     */
    let revoking: Promise<void> | null = null;
    /** A "Reset device" is running: a late 401 must not bring the revoked notice back. */
    let resetting = false;

    const handleRevoked = (rejectedToken: string): Promise<void> => {
        if (resetting) {
            return Promise.resolve();
        }

        // Several requests are in flight at the door, so one revocation
        // produces several 401s. Only the first may wipe; a rejection of a
        // token this window has already moved off is old news and must not
        // turn the "revoked" notice into a blank pairing screen.
        const action = revocationAction(
            rejectedToken,
            deviceToken.value,
            revoking !== null,
        );

        if (action === 'ignore') {
            return Promise.resolve();
        }

        if (action === 'join' && revoking !== null) {
            return revoking;
        }

        revoking = revoke(rejectedToken).finally(() => {
            revoking = null;
        });

        return revoking;
    };

    async function revoke(rejectedToken: string): Promise<void> {
        // Before anything awaits: a pass or scan in flight must stop writing
        // now, not after the wipe has finished.
        generation.bump();

        let wiped = true;

        try {
            wiped = await wipeIfCurrent(rejectedToken);
        } finally {
            // A failed wipe still leaves the pairing screen (wiped stays true).
            if (wiped) {
                resetToPairing(true);
            }
        }

        if (!wiped) {
            // Nothing stored means the wipe already happened elsewhere: keep
            // the notice. A newer stored token is another window's pairing:
            // follow it.
            if (afterUnwiped(await readStoredToken()) === 'keep-notice') {
                resetToPairing(true);

                return;
            }

            resetToPairing(false);
            await hydrate();
        }
    }

    /**
     * The operator's own "Reset device": wipe the stores and show the pairing
     * screen, without the "revoked" notice (nobody revoked anything, the
     * operator chose this). Unsynced scans are lost, which the dialog says
     * before it gets here. Like `revoke()`, the generation moves first so a
     * pass or flush in flight stops writing, and a failed wipe still leaves
     * the pairing screen.
     */
    async function resetDevice(): Promise<void> {
        generation.bump();
        resetting = true;

        try {
            await wipeEverything();
        } finally {
            resetToPairing(false);
            resetting = false;
        }
    }

    /** Pairs with a token from the `#pair=` fragment or the paste field. */
    async function pair(token: string): Promise<void> {
        generation.bump();
        // A tablet that is already paired (and hydrated) keeps the old
        // pairing's name tag, crew, checks and feed in memory otherwise: the
        // disk wipe below does not reach them, and the required name-tag
        // screen would be skipped.
        resetToPairing(false);
        revokedNotice.value = false;
        unreachable.value = false;
        invalidLink.value = false;
        pairFailed.value = false;

        try {
            // A new pairing starts from nothing: whatever an earlier device
            // left in IndexedDB is not this device's.
            await wipeAll();
            await setDeviceToken(token);
            deviceToken.value = token;
            // Bumped again now the new token is in place: a pass that started
            // in the window above carried the old token and must not write.
            generation.bump();
            stripPairFragment();
        } catch {
            // Leave nothing half-paired on screen, and say so.
            resetToPairing(false);
            pairFailed.value = true;

            return;
        }

        await sync();
    }

    async function sync(): Promise<void> {
        if (deviceToken.value === null) {
            return;
        }

        await guarded(runSync);
    }

    /**
     * One sync pass. Every step is allowed to fail — an unreachable server is
     * the condition this client exists for, not an error state — except a
     * rejection (401), which `guarded()` turns into a wipe.
     */
    async function runSync(): Promise<void> {
        // Another window on this origin may have paired since this one did:
        // the shared store is the truth, so follow it instead of syncing an
        // old token.
        if ((await readStoredToken()) !== deviceToken.value) {
            await hydrate();

            return;
        }

        const gen = generation.current();
        const superseded = (): boolean => !generation.isCurrent(gen);
        // One client, and so one token, for the whole pass.
        const client = api.value;

        try {
            const fetched = await client.signingKeys();

            if (superseded()) {
                return;
            }

            keys.value = fetched;
            await putState('keys', fetched);
        } catch (error) {
            if (error instanceof DeviceRejectedError) {
                throw error;
            }
            // Keep the cached key set; it is what lets the door keep deciding.
        }

        try {
            const delta = await client.delta(cursor.value);

            for (const entry of delta.entries) {
                if (superseded()) {
                    return;
                }

                // Each kind into its own place. `entry_conditions`
                // deliberately never reaches the delta store: that store is
                // keyed by admission id, so the two would overwrite each other.
                if (entry.kind === 'entry_conditions') {
                    const conditions = entry.payload?.conditions ?? [];
                    await putConditions({
                        admission_id: entry.admission_id,
                        conditions,
                    });
                    conditionsByAdmission.value.set(
                        entry.admission_id,
                        conditions,
                    );
                } else if (entry.kind === 'check_in_cancelled') {
                    // The delta store is keyed by admission id, so putting the
                    // cancellation would overwrite the `checked_in` row; a
                    // stored `revoked` is left alone.
                    await deleteDeltaEntryIfKind(
                        entry.admission_id,
                        'checked_in',
                    );
                    applyPresenceEntry(checkedIn.value, entry);
                } else {
                    await putDeltaEntry(entry);

                    if (entry.kind === 'revoked') {
                        revoked.value.add(entry.admission_id);
                    } else {
                        applyPresenceEntry(checkedIn.value, entry);
                    }
                }

                for (const hook of deltaEntryHooks) {
                    if (superseded()) {
                        return;
                    }

                    await runHook(() => hook(entry, superseded));
                }
            }

            if (superseded()) {
                return;
            }

            const nextContext: DeviceContext = {
                event: delta.event,
                checkpoint: delta.checkpoint,
                device: delta.device,
            };

            cursor.value = delta.next;
            days.value = delta.days;
            reentryPolicy.value = delta.reentry_policy;

            if (delta.crew_admissions !== undefined) {
                crewAdmissions.value = new Set(delta.crew_admissions);
            }

            // Absent from a server older than #759: the door keeps what it has.
            if (delta.badge_handouts !== undefined) {
                badgeHandouts.value = delta.badge_handouts;
            }

            pollSeconds.value = delta.poll_seconds;
            staleAfterSeconds.value = delta.stale_after_seconds;
            lastSyncedAt.value = new Date();
            context.value = nextContext;
            eventId.value = nextContext.event.id;
            unreachable.value = false;
            syncFailed.value = false;

            const persisted: Array<[string, unknown]> = [
                ['cursor', delta.next],
                ['days', delta.days],
                ['reentry_policy', delta.reentry_policy],
                ...(delta.crew_admissions === undefined
                    ? []
                    : ([['crew_admissions', delta.crew_admissions]] as Array<
                          [string, unknown]
                      >)),
                ...(delta.badge_handouts === undefined
                    ? []
                    : ([['badge_handouts', delta.badge_handouts]] as Array<
                          [string, unknown]
                      >)),
                ['poll_seconds', delta.poll_seconds],
                ['stale_after_seconds', delta.stale_after_seconds],
                ['last_synced_at', lastSyncedAt.value.toISOString()],
                ['context', nextContext],
            ];

            for (const [key, value] of persisted) {
                if (superseded()) {
                    return;
                }

                await putState(key, value);
            }

            for (const hook of deltaHooks) {
                if (superseded()) {
                    return;
                }

                await runHook(() => hook(delta, superseded));
            }
        } catch (error) {
            if (error instanceof DeviceRejectedError) {
                throw error;
            }

            if (superseded()) {
                return;
            }

            // Only worth saying while there is nothing else to show: a device
            // that already knows its event just carries on offline.
            unreachable.value = context.value === null;
            syncFailed.value = true;

            return;
        }

        if (superseded()) {
            return;
        }

        await flush({ client, gen });
    }

    /**
     * The queue's port, with every write that outlives a wipe switched off: a
     * flush in flight when the device is reset must not put the old device's
     * results back into the emptied stores.
     */
    function livePort(gen: number): QueuePort {
        const live = async <T>(
            write: () => Promise<T>,
        ): Promise<T | undefined> =>
            generation.isCurrent(gen) ? write() : undefined;

        return {
            ...idbPort,
            markSynced: async (ids) =>
                void (await live(() => idbPort.markSynced(ids))),
            markHistorySynced: async (ids) =>
                void (await live(() => idbPort.markHistorySynced(ids))),
            putRejected: (entry) => live(() => idbPort.putRejected(entry)),
        };
    }

    /**
     * Uploads buffered scans, one flush at a time; a request meanwhile
     * becomes a single rerun (poll, scan, release and online all ask). The
     * server is authoritative; this only reports. A rejection (401) is
     * rethrown for `guarded()`: it is a wipe, not "offline".
     */
    const flush = createSerial(
        skipSuperseded(
            (gen) => generation.isCurrent(gen),
            (job: { client: EntranceApi; gen: number }) =>
                runFlush(job.client, job.gen),
        ),
    );

    /** Asks for a flush of what the device holds now, with the token it holds now. */
    const requestFlush = (): Promise<void> =>
        flush({ client: api.value, gen: generation.current() });

    async function runFlush(client: EntranceApi, gen: number): Promise<void> {
        try {
            const outcome = await queueFlush(client, livePort(gen));

            if (!generation.isCurrent(gen)) {
                return;
            }

            syncFailed.value = outcome.failed;

            for (const hook of flushedHooks) {
                try {
                    hook(outcome);
                } catch (hookError) {
                    console.error(hookError);
                }
            }
        } catch (error) {
            if (error instanceof DeviceRejectedError) {
                throw error;
            }

            if (generation.isCurrent(gen)) {
                syncFailed.value = true;
            }
        }

        if (generation.isCurrent(gen)) {
            pendingCount.value = (await pendingItems()).length;
        }
    }

    function startPolling(): void {
        window.clearInterval(timer);
        timer = window.setInterval(
            () => void sync(),
            Math.max(1, pollSeconds.value) * 1000,
        );
    }

    function onOnline(): void {
        online.value = true;
        void sync();
    }

    function onOffline(): void {
        online.value = false;
    }

    // The server sets the pace (it can slow the fleet down); follow it.
    watch(pollSeconds, () => {
        if (timer !== undefined) {
            startPolling();
        }
    });

    /**
     * Boots the session: listeners, hydrate, the `#pair=` fragment, the first
     * sync, the poll and the clock. Call once from `onMounted`.
     */
    async function start(): Promise<void> {
        if (stopped) {
            return;
        }

        window.addEventListener('online', onOnline);
        window.addEventListener('offline', onOffline);
        await hydrate();

        if (stopped) {
            return;
        }

        ready.value = true;

        const fromFragment = parsePairFragment(window.location.hash);

        if (
            fromFragment === null &&
            new URLSearchParams(window.location.hash.replace(/^#/, '')).has(
                'pair',
            )
        ) {
            // A pairing link that is cut off or mangled: say so, and do not
            // leave it in the address bar.
            invalidLink.value = true;
            stripPairFragment();
        }

        if (fromFragment !== null) {
            await pair(fromFragment);
        } else {
            void sync();
        }

        if (stopped) {
            return;
        }

        startPolling();
        clock = window.setInterval(() => (now.value = new Date()), 10_000);
    }

    /** Undoes `start()`: call from `onUnmounted`. */
    function stop(): void {
        stopped = true;
        window.clearInterval(timer);
        window.clearInterval(clock);
        window.removeEventListener('online', onOnline);
        window.removeEventListener('offline', onOffline);
    }

    return {
        // pairing and status
        ready,
        deviceToken,
        context,
        eventId,
        revokedNotice,
        unreachable,
        invalidLink,
        pairFailed,
        syncFailed,
        online,
        pendingCount,
        lastSyncedAt,
        now,
        pollSeconds,
        staleAfterSeconds,
        cursor,
        generation,
        api,
        eventName,
        checkpointName,
        stationLabel,
        stale,
        syncState,
        // the cached feed
        keys,
        days,
        reentryPolicy,
        crewAdmissions,
        badgeHandouts,
        revoked,
        checkedIn,
        conditionsByAdmission,
        localState,
        // behaviour
        hydrate,
        pair,
        sync,
        runSync,
        guarded,
        handleRevoked,
        resetToPairing,
        resetDevice,
        requestFlush,
        start,
        stop,
        // extension hooks
        onReset,
        onHydrate,
        onDeltaEntry,
        onDelta,
        onFlushed,
    };
}

export type DoorSession = ReturnType<typeof useDoorSession>;
