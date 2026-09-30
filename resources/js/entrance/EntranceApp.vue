<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { createDeduper } from './lib/camera';
import { codeAction, isOversizedCode } from './lib/codeAction';
import { checkedInKey, evaluateScan } from './lib/evaluate';
import type { EventDay, LocalState, ReentryPolicy } from './lib/evaluate';
import {
    getSoundEnabled,
    playFeedback,
    setSoundEnabled,
    unlockAudio,
} from './lib/feedback';
import { createGeneration } from './lib/generation';
import {
    afterUnwiped,
    guardDevice,
    parsePairFragment,
    revocationAction,
    stripPairFragment,
    wipeIfRejectedIsCurrent,
} from './lib/pairing';
import {
    dropUnsyncedScan,
    enqueue,
    flush as queueFlush,
    idbPort,
    releaseOrphanedAwaiting,
} from './lib/queue';
import type { QueuePort } from './lib/queue';
import { createSerial, skipSuperseded } from './lib/serial';
import {
    allConditions,
    allDeltaEntries,
    allRejected,
    getDeviceToken,
    getState,
    markAllRejectedSeen,
    pendingScans,
    putConditions,
    putDeltaEntry,
    putHistory,
    putState,
    resolveConditions,
    setDeviceToken,
    wipeAll,
} from './lib/store';
import type {
    ConditionOutcome,
    DoorCondition,
    RejectedAfterSync,
} from './lib/store';
import { DeviceRejectedError, EntranceApi, isStale } from './lib/sync';
import type { DeviceContext } from './lib/sync';
import type { SigningKey } from './lib/token';
import { ticketReference } from './lib/token';
import {
    buildVerdict,
    oversizedVerdict,
    unrecordedVerdict,
} from './lib/verdict';
import type { Verdict } from './lib/verdict';
import PairingScreen from './screens/PairingScreen.vue';
import RejectedList from './screens/RejectedList.vue';
import ScanScreen from './screens/ScanScreen.vue';
import VerdictOverlay from './screens/VerdictOverlay.vue';

/**
 * The door client's state machine (ADR-0033): owns the token, the cached feed,
 * the sync timers and the scan pipeline, and hands everything visible to the
 * screens.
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

type Screen = 'pairing' | 'scan';

/**
 * Pairing state (entrance PWA design §6.1). The token lives in IndexedDB and
 * is loaded by `hydrate()`; `context` (event, checkpoint, device label) comes
 * from the delta, never from the operator. `ready` keeps the pairing screen
 * from flashing while IndexedDB is still being read.
 */
const ready = ref(false);
const deviceToken = ref<string | null>(null);
const context = ref<DeviceContext | null>(null);
const eventId = ref('');
const revokedNotice = ref(false);
const unreachable = ref(false);
const invalidLink = ref(false);
const pairFailed = ref(false);
/** Bumped by every reset and pairing, so a pass in flight cannot write back. */
const generation = createGeneration();

const screen = computed<Screen>(() =>
    ready.value && context.value !== null ? 'scan' : 'pairing',
);
const eventName = computed(() => context.value?.event.name ?? '');
const checkpointName = computed(() => context.value?.checkpoint.name ?? '');

const keys = ref<SigningKey[]>([]);
const days = ref<EventDay[]>([]);
const reentryPolicy = ref<ReentryPolicy>('unlimited');
const revoked = ref<Set<string>>(new Set());
const checkedIn = ref<Set<string>>(new Set());
const cursor = ref(0);
const pollSeconds = ref(30);
const staleAfterSeconds = ref(900);
const lastSyncedAt = ref<Date | null>(null);
const now = ref(new Date());
const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine);
const pendingCount = ref(0);

/** What the door shows for the scan in front of it, and the sheets over the scanner. */
const scanDirection = ref<'in' | 'out'>('in');
const verdict = ref<Verdict | null>(null);
const soundOn = ref(true);
const rejected = ref<RejectedAfterSync[]>([]);
const rejectedOpen = ref(false);
const syncFailed = ref(false);
const scanScreen = ref<InstanceType<typeof ScanScreen> | null>(null);
/** A scan is being decided and recorded: another code meanwhile is ignored. */
let handling = false;

/**
 * The document checks per admission, from the feed's `entry_conditions`
 * entries (ADR-0066 §6.4), and the one scan currently waiting for an answer.
 *
 * A scan with checks is buffered but held back from the upload until staff
 * answer or the next person is scanned: the outcome belongs to the scan, and
 * the server is idempotent per `client_scan_id`, so a scan uploaded before
 * the answer existed could never carry it afterwards. Nothing is ever lost —
 * the row is in IndexedDB from the moment it is scanned; only its upload
 * waits.
 */
const conditionsByAdmission = ref<Map<string, DoorCondition[]>>(new Map());
const pendingChecks = ref<DoorCondition[]>([]);
const pendingScanId = ref<string | null>(null);
const answers = ref<Record<string, 'confirmed' | 'refused'>>({});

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
const rejectedUnseen = computed(
    () => rejected.value.filter((entry) => !entry.seen).length,
);
const overlayOpen = computed(
    () => verdict.value !== null || rejectedOpen.value,
);

let timer: number | undefined;
let clock: number | undefined;

const api = computed(
    () => new EntranceApi(window.location.origin, deviceToken.value ?? ''),
);

function localState(): LocalState {
    return {
        eventId: eventId.value,
        keys: keys.value,
        days: days.value,
        reentryPolicy: reentryPolicy.value,
        revoked: revoked.value,
        checkedIn: checkedIn.value,
    };
}

/** What is on screen for one scan and nothing of the device's stored data. */
function resetTransient(): void {
    verdict.value = null;
    pendingChecks.value = [];
    pendingScanId.value = null;
    answers.value = {};
    rejected.value = [];
    rejectedOpen.value = false;
    scanDirection.value = 'in';
}

async function hydrate(): Promise<void> {
    // Also the path that follows another window's pairing: whatever this
    // window had on screen belonged to the old pairing.
    resetTransient();

    deviceToken.value = await getDeviceToken();
    context.value = (await getState<DeviceContext>('context')) ?? null;
    eventId.value = context.value?.event.id ?? '';
    keys.value = (await getState<SigningKey[]>('keys')) ?? [];
    days.value = (await getState<EventDay[]>('days')) ?? [];
    reentryPolicy.value =
        (await getState<ReentryPolicy>('reentry_policy')) ?? 'unlimited';
    cursor.value = (await getState<number>('cursor')) ?? 0;
    pollSeconds.value = (await getState<number>('poll_seconds')) ?? 30;
    staleAfterSeconds.value =
        (await getState<number>('stale_after_seconds')) ?? 900;

    const syncedAt = await getState<string>('last_synced_at');
    lastSyncedAt.value = syncedAt === undefined ? null : new Date(syncedAt);

    const entries = await allDeltaEntries();
    revoked.value = new Set(
        entries.filter((e) => e.kind === 'revoked').map((e) => e.admission_id),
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

    // A reload strands rows that waited for an answer that only lived in
    // memory: let them go up as "nothing was checked".
    await releaseOrphanedAwaiting();
    rejected.value = await allRejected();
    pendingCount.value = (await pendingScans()).length;
}

/**
 * Runs network work for the paired device. A 401 from any endpoint wipes
 * this device and returns it to the pairing screen with a "revoked" notice;
 * unsynced scans are lost by design (the console log keeps what did sync).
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
    revoked.value = new Set();
    checkedIn.value = new Set();
    conditionsByAdmission.value = new Map();
    cursor.value = 0;
    lastSyncedAt.value = null;
    pendingCount.value = 0;
    unreachable.value = false;
    revokedNotice.value = wasRevoked;
    // The in-memory half of what the wipe emptied: verdict, checks and
    // answers, rejected list and sheet, direction (via resetTransient).
    resetTransient();
    syncFailed.value = false;
    // Later slices append the reset of each ref they add to the door app here
    // (name tag, crew, search sheet, scan history ...): nothing of the old
    // device may survive a wipe.
}

/**
 * The wipe-and-show-pairing path for callers that see a rejection outside
 * `guarded()` (the search sheet's `device-rejected` event in Task 4.6). Pass
 * the token the rejected request carried (`DeviceRejectedError.token`). Only
 * when it is still the stored token is this device wiped, with the "revoked"
 * notice. If another window has paired a newer token since, nothing is wiped:
 * this instance drops what it holds in memory and follows the stored pairing.
 * Later slices call this, they do not duplicate it.
 */
let revoking: Promise<void> | null = null;

const handleRevoked = (rejectedToken: string): Promise<void> => {
    // Several requests are in flight at the door, so one revocation produces
    // several 401s. Only the first may wipe; a rejection of a token this
    // window has already moved off is old news and must not turn the
    // "revoked" notice into a blank pairing screen.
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
    // Before anything awaits: a pass or scan in flight must stop writing now,
    // not after the wipe has finished.
    generation.bump();

    let wiped = true;

    try {
        wiped = await wipeIfRejectedIsCurrent(rejectedToken);
    } finally {
        // A failed wipe still leaves the pairing screen (wiped stays true).
        if (wiped) {
            resetToPairing(true);
        }
    }

    if (!wiped) {
        // Nothing stored means the wipe already happened elsewhere: keep the
        // notice. A newer stored token is another window's pairing: follow it.
        if (afterUnwiped(await getDeviceToken()) === 'keep-notice') {
            resetToPairing(true);

            return;
        }

        resetToPairing(false);
        await hydrate();
    }
}

/** Pairs with a token from the `#pair=` fragment or the paste field. */
async function pair(token: string): Promise<void> {
    generation.bump();
    revokedNotice.value = false;
    unreachable.value = false;
    invalidLink.value = false;
    pairFailed.value = false;

    try {
        // A new pairing starts from nothing: whatever an earlier device left
        // in IndexedDB is not this device's.
        await wipeAll();
        await setDeviceToken(token);
        deviceToken.value = token;
        // Bumped again now the new token is in place: a pass that started in
        // the window above carried the old token and must not write.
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

/** The operator's own pairing (camera or paste field): a real tap, so audio may start. */
function onPairRequested(token: string): void {
    unlockAudio();
    void pair(token);
}

async function sync(): Promise<void> {
    if (deviceToken.value === null) {
        return;
    }

    await guarded(runSync);
}

/**
 * One sync pass. Every step is allowed to fail — an unreachable server is the
 * condition this client exists for, not an error state — except a rejection
 * (401), which `guarded()` turns into a wipe.
 */
async function runSync(): Promise<void> {
    // Another window on this origin may have paired since this one did: the
    // shared store is the truth, so follow it instead of syncing an old token.
    if ((await getDeviceToken()) !== deviceToken.value) {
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

            // Each kind into its own place. `entry_conditions` deliberately
            // never reaches the delta store: that store is keyed by
            // admission id, so the two would overwrite each other.
            if (entry.kind === 'entry_conditions') {
                const conditions = entry.payload?.conditions ?? [];
                await putConditions({
                    admission_id: entry.admission_id,
                    conditions,
                });
                conditionsByAdmission.value.set(entry.admission_id, conditions);

                continue;
            }

            await putDeltaEntry(entry);

            if (entry.kind === 'revoked') {
                revoked.value.add(entry.admission_id);
            } else if (entry.kind === 'checked_in') {
                checkedIn.value.add(entry.admission_id);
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
    const live = async <T,>(write: () => Promise<T>): Promise<T | undefined> =>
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
 * Uploads buffered scans, one flush at a time; a request meanwhile becomes a
 * single rerun (poll, scan, release and online all ask). The server is
 * authoritative; this only reports. A rejection (401) is rethrown for
 * `guarded()`: it is a wipe, not "offline".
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

        if (outcome.rejectedAfterSync.length > 0) {
            const known = new Set(rejected.value.map((r) => r.client_scan_id));

            rejected.value = [
                ...outcome.rejectedAfterSync.filter(
                    (r) => !known.has(r.client_scan_id),
                ),
                ...rejected.value,
            ];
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
        pendingCount.value = (await pendingScans()).length;
    }
}

/**
 * Decides locally, records locally, uploads later. The decision shown to door
 * staff is never delayed on the network. Every code either becomes a verdict
 * or hands the camera back: a scanner that paused itself for a code we
 * dropped would leave the door deaf.
 */
async function onCode(raw: string): Promise<void> {
    const code = raw.trim();
    const action =
        code === ''
            ? 'ignore'
            : codeAction(verdict.value?.kind ?? null, handling);

    if (action === 'ignore') {
        // With a verdict open the scanner is resumed when it closes; without
        // one the code (empty, or one that arrived mid-scan) must not leave
        // the scanner paused. A scan in flight resumes it itself if it ends
        // with no verdict.
        if (verdict.value === null && !handling) {
            scanScreen.value?.resume();
        }

        return;
    }

    handling = true;

    try {
        if (action === 'close-and-process') {
            await closeVerdict();
        }

        await scan(code);
    } catch (error) {
        console.error(error);
    } finally {
        handling = false;

        if (verdict.value === null) {
            scanScreen.value?.resume();
        }
    }
}

/** A scanner's code that arrived while a verdict was up (the overlay collects it). */
const overlayDeduper = createDeduper();

function onOverlayCode(code: string): void {
    if (overlayDeduper.accept(code)) {
        void onCode(code);
    }
}

async function scan(code: string): Promise<void> {
    const gen = generation.current();
    const superseded = (): boolean => !generation.isCurrent(gen);

    // Whoever was on screen a moment ago is behind the person now at the
    // door: release their scan with whatever was answered (ADR-0066), so a
    // check nobody got round to never holds a buffer back.
    await releasePendingScan();

    const direction = scanDirection.value;

    // Not a ticket, and not storable: the server refuses a whole batch that
    // carries a token this long, which would block everything queued behind
    // it. Answered here, never enqueued.
    if (isOversizedCode(code)) {
        verdict.value = oversizedVerdict(direction, crypto.randomUUID());
        pendingChecks.value = [];
        pendingScanId.value = null;
        answers.value = {};
        playFeedback('refuse', soundOn.value);

        if (direction === 'out') {
            scanDirection.value = 'in';
        }

        return;
    }

    const at = new Date();
    const decision = evaluateScan(code, localState(), at, direction);

    // ADR-0066 checks are entry conditions: none owed on the way out.
    const checks =
        decision.accepted && direction === 'in'
            ? (conditionsByAdmission.value.get(decision.admissionId) ?? [])
            : [];
    const clientScanId = crypto.randomUUID();

    try {
        await enqueue(
            {
                type: 'scan',
                client_scan_id: clientScanId,
                token: code,
                scanned_at: at.toISOString(),
                direction,
                conditions_checked: [],
            },
            idbPort,
            {
                result: decision.accepted ? 'accepted' : 'rejected',
                reason: decision.accepted ? null : decision.reason,
                awaiting: checks.length > 0,
            },
        );
    } catch (error) {
        // Nothing was stored, so nothing may count as admitted: say so and
        // let the guest scan again.
        console.error(error);

        if (!superseded()) {
            verdict.value = unrecordedVerdict(direction, clientScanId);
            playFeedback('refuse', soundOn.value);
        }

        return;
    }

    if (superseded()) {
        // The device was wiped or re-paired meanwhile: the row belongs to
        // nobody now.
        await dropUnsyncedScan(clientScanId);

        return;
    }

    if (decision.accepted && direction === 'in') {
        // Remembered immediately so a second scan at THIS lane is caught even
        // before the delta has told the others.
        checkedIn.value.add(
            checkedInKey(
                decision.admissionId,
                reentryPolicy.value,
                decision.dayId,
            ),
        );
    }

    if (decision.admissionId !== null) {
        try {
            await putHistory({
                client_scan_id: clientScanId,
                admission_id: decision.admissionId,
                ticket_reference: ticketReference(decision.admissionId),
                token: code,
                direction,
                scanned_at: at.toISOString(),
                accepted: decision.accepted,
                synced: false,
            });
        } catch (error) {
            // History only feeds search and undo; the scan itself is safe.
            console.error(error);
        }
    }

    if (superseded()) {
        await dropUnsyncedScan(clientScanId);

        return;
    }

    pendingChecks.value = checks;
    pendingScanId.value = checks.length > 0 ? clientScanId : null;
    answers.value = {};

    verdict.value = buildVerdict({
        decision,
        direction,
        checks,
        ticketType: null,
        clientScanId,
    });
    playFeedback(decision.accepted ? 'accept' : 'refuse', soundOn.value);

    if (direction === 'out') {
        scanDirection.value = 'in'; // OUT is a one-shot: never leave the lane switched
    }

    pendingCount.value = (await pendingScans()).length;
    void guarded(requestFlush);
}

/** Door staff answered one check. The scan is released on Continue/close. */
function answerCheck(key: string, outcome: 'confirmed' | 'refused'): void {
    answers.value = { ...answers.value, [key]: outcome };
}

/**
 * Hands the answers to the buffered scan and lets it upload. Called when the
 * verdict is closed and again when the next person is scanned — a check left
 * unanswered uploads as "nothing was checked", which is the honest record of
 * a door that moved on. Safe to call twice: the first call clears the id
 * before it awaits anything.
 */
async function releasePendingScan(): Promise<void> {
    const clientScanId = pendingScanId.value;

    pendingScanId.value = null;
    pendingChecks.value = [];

    if (clientScanId === null) {
        return;
    }

    const outcomes: ConditionOutcome[] = Object.entries(answers.value).map(
        ([key, outcome]) => ({ key, outcome }),
    );

    answers.value = {};

    await resolveConditions(clientScanId, outcomes);

    pendingCount.value = (await pendingScans()).length;

    void guarded(requestFlush);
}

/** Idempotent: the auto-close timer and a tap may both arrive. */
async function closeVerdict(): Promise<void> {
    if (verdict.value === null) {
        return;
    }

    // Answers are read by the release before it awaits; the verdict going
    // null makes ScanScreen resume the camera.
    const release = releasePendingScan();

    verdict.value = null;
    await release;
}

async function markRejectedSeen(): Promise<void> {
    rejected.value = rejected.value.map((entry) => ({ ...entry, seen: true }));
    await markAllRejectedSeen();
}

async function openRejected(): Promise<void> {
    // Set before the sheet mounts and takes focus, so the wedge input does
    // not pull it back.
    rejectedOpen.value = true;
    await markRejectedSeen();
}

async function closeRejected(): Promise<void> {
    rejectedOpen.value = false;
    // Anything that arrived while the sheet was open was seen there.
    await markRejectedSeen();
}

async function toggleSound(): Promise<void> {
    soundOn.value = !soundOn.value;
    await setSoundEnabled(soundOn.value);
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

// A device reopened from the home screen has not been tapped yet, and would
// stay silent through every auto-closing green: the first touch unlocks audio.
function unlockOnFirstTouch(): void {
    unlockAudio();
}

onMounted(async () => {
    document.addEventListener('pointerdown', unlockOnFirstTouch, {
        once: true,
    });
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    soundOn.value = await getSoundEnabled();
    await hydrate();
    ready.value = true;

    const fromFragment = parsePairFragment(window.location.hash);

    if (
        fromFragment === null &&
        new URLSearchParams(window.location.hash.replace(/^#/, '')).has('pair')
    ) {
        // A pairing link that is cut off or mangled: say so, and do not leave
        // it in the address bar.
        invalidLink.value = true;
        stripPairFragment();
    }

    if (fromFragment !== null) {
        await pair(fromFragment);
    } else {
        void sync();
    }

    startPolling();
    clock = window.setInterval(() => (now.value = new Date()), 10_000);
});

onUnmounted(() => {
    document.removeEventListener('pointerdown', unlockOnFirstTouch);
    window.clearInterval(timer);
    window.clearInterval(clock);
    window.removeEventListener('online', onOnline);
    window.removeEventListener('offline', onOffline);
});
</script>

<template>
    <div class="door">
        <PairingScreen
            v-if="ready && screen === 'pairing'"
            :connecting="deviceToken !== null && !unreachable"
            :unreachable="unreachable"
            :revoked="revokedNotice"
            :invalid-link="invalidLink"
            :pair-failed="pairFailed"
            @pair="onPairRequested"
            @retry="sync"
        />
        <template v-else-if="ready">
            <ScanScreen
                ref="scanScreen"
                v-model:direction="scanDirection"
                :event-name="eventName"
                :checkpoint-name="checkpointName"
                :sync-state="syncState"
                :queued="pendingCount"
                :rejected-unseen="rejectedUnseen"
                :rejected-total="rejected.length"
                :sheet-open="rejectedOpen"
                :verdict="verdict"
                :sound-on="soundOn"
                :overlay-open="overlayOpen"
                @code="onCode"
                @open-rejected="openRejected"
                @toggle-sound="toggleSound"
            />
            <!-- The click reaches the overlay's own handler too (fallthrough):
                 the first tap on any verdict unlocks the audio context. -->
            <VerdictOverlay
                v-if="verdict"
                :key="verdict.clientScanId"
                :verdict="verdict"
                :answers="answers"
                @click="unlockAudio()"
                @answer="answerCheck"
                @continue="closeVerdict"
                @close="closeVerdict"
                @code="onOverlayCode"
            />
            <RejectedList
                v-if="rejectedOpen"
                :items="rejected"
                @close="closeRejected"
            />
        </template>
    </div>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008, .ai/rules/resources.md). The token
   definitions are imported by `entrance-client.ts` so this bundle carries its
   own copy — a door tablet booting from cache with no uplink cannot rely on
   any stylesheet the rest of the app would have loaded for it. */
.door {
    min-height: 100vh;
    background: var(--surface);
    color: var(--text);
    font-family: var(--font-sans);
}
</style>
