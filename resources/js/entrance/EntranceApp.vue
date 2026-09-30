<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { checkedInKey, evaluateScan, REJECTION } from './lib/evaluate';
import type {
    Decision,
    EventDay,
    LocalState,
    ReentryPolicy,
    RejectionReason,
} from './lib/evaluate';
import { createGeneration } from './lib/generation';
import { t } from './lib/i18n';
import {
    guardDevice,
    parsePairFragment,
    stripPairFragment,
    wipeIfRejectedIsCurrent,
} from './lib/pairing';
import {
    allConditions,
    allDeltaEntries,
    bufferScan,
    getDeviceToken,
    getState,
    markSynced,
    pendingScans,
    putConditions,
    putDeltaEntry,
    putState,
    resolveConditions,
    setDeviceToken,
    wipeAll,
} from './lib/store';
import type { ConditionOutcome, DoorCondition } from './lib/store';
import { DeviceRejectedError, EntranceApi, isStale } from './lib/sync';
import type { DeviceContext } from './lib/sync';
import type { SigningKey } from './lib/token';
import PairingScreen from './screens/PairingScreen.vue';

/**
 * The door screen (ADR-0033).
 *
 * Three things it deliberately does NOT do:
 * - show a holder's name: the delta is PII-free by design, so the device has
 *   no name to show and must not acquire one. Since ADR-0066 it does show
 *   what this admission owes at the door — "Document check — Student ID" —
 *   which is a label beside an opaque id and still says nothing about a
 *   person (spec §11);
 * - take payment: ADR-0018 keeps door payment a Commerce point-of-sale
 *   operation that requires connectivity, on its own separately authorized
 *   screen;
 * - stop when the feed is stale: it degrades to signature-only and says so,
 *   because a closed door ruins an event.
 */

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
const pendingCount = ref(0);
const manualToken = ref('');
const lastDecision = ref<Decision | null>(null);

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
const pendingOutcomes = ref<Record<string, 'confirmed' | 'refused'>>({});

/**
 * The refusal as a sentence staff can read out. The same words the console
 * uses for the same reason code (`CheckInRejectionReason::consoleSentence()`),
 * so the two surfaces share one translation.
 */
function reasonSentence(reason: RejectionReason): string {
    const sentences: Record<RejectionReason, string> = {
        [REJECTION.UnknownAdmission]: t('This ticket does not exist.'),
        [REJECTION.InvalidSignature]: t(
            'The ticket code could not be verified.',
        ),
        [REJECTION.TokenExpired]: t('The ticket code has expired.'),
        [REJECTION.NonceSuperseded]: t(
            'This ticket code has been replaced by a newer one.',
        ),
        [REJECTION.AdmissionNotValid]: t(
            'This ticket is not valid: it has been revoked or is outside its validity period.',
        ),
        [REJECTION.OutsideEventDay]: t(
            'There is no event day today, so nobody can be checked in right now.',
        ),
        [REJECTION.NotValidOnThisDay]: t(
            'This ticket is not valid on this event day.',
        ),
        [REJECTION.ReentryNotPermitted]: t(
            'This event does not permit re-entry, and this ticket has already been used to enter.',
        ),
        [REJECTION.WrongEvent]: t('This ticket belongs to a different event.'),
    };

    return sentences[reason] ?? reason;
}

const stale = computed(() =>
    isStale(lastSyncedAt.value, staleAfterSeconds.value, now.value),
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

async function hydrate(): Promise<void> {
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
    lastDecision.value = null;
    pendingChecks.value = [];
    pendingScanId.value = null;
    pendingOutcomes.value = {};
    unreachable.value = false;
    manualToken.value = '';
    revokedNotice.value = wasRevoked;
    // Later slices append the reset of each ref they add to the door app here
    // (verdict, rejected list, name tag, crew, search sheet, scan history ...):
    // nothing of the old device may survive a wipe.
}

/**
 * The wipe-and-show-pairing path for callers that see a rejection outside
 * `guarded()` (the flush in Task 2.11, the search sheet's `device-rejected`
 * event in Task 4.6). Pass the token the rejected request carried
 * (`DeviceRejectedError.token`). Only when it is still the stored token is
 * this device wiped, with the "revoked" notice. If another window has paired
 * a newer token since, nothing is wiped: this instance drops what it holds in
 * memory and follows the stored pairing. Later slices call this, they do not
 * duplicate it.
 */
const handleRevoked = async (rejectedToken: string): Promise<void> => {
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
        resetToPairing(false);
        await hydrate();
    }
};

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

        return;
    }

    if (superseded()) {
        return;
    }

    await flush(client);
}

/** Uploads buffered scans. The server is authoritative; this only reports. */
async function flush(client: EntranceApi = api.value): Promise<void> {
    const gen = generation.current();
    const buffered = await pendingScans();

    if (buffered.length === 0) {
        pendingCount.value = 0;

        return;
    }

    try {
        const response = await client.submitScans(
            buffered.map((scan) => ({
                token: scan.token,
                client_scan_id: scan.client_scan_id,
                scanned_at: scan.scanned_at,
                direction: scan.direction,
                conditions_checked: scan.conditions_checked ?? [],
            })),
        );

        if (!generation.isCurrent(gen)) {
            return;
        }

        await markSynced(
            response.results.map((result) => result.client_scan_id),
        );
        pendingCount.value = (await pendingScans()).length;
    } catch (error) {
        if (error instanceof DeviceRejectedError) {
            throw error;
        }
        // Still buffered; the next pass tries again.
    }
}

/**
 * Decides locally, records locally, uploads later. The decision shown to door
 * staff is never delayed on the network.
 */
async function scan(
    token: string,
    direction: 'in' | 'out' = 'in',
): Promise<void> {
    // Whoever was on screen a moment ago is behind the person now at the
    // door: release their scan with whatever was answered, so a check nobody
    // got round to never holds a buffer back.
    await releasePendingScan();

    const at = new Date();
    const decision = evaluateScan(token, localState(), at);

    lastDecision.value = decision;

    if (decision.accepted) {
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

    const checks = decision.accepted
        ? (conditionsByAdmission.value.get(decision.admissionId) ?? [])
        : [];
    const clientScanId = crypto.randomUUID();

    await bufferScan({
        client_scan_id: clientScanId,
        token,
        scanned_at: at.toISOString(),
        direction,
        local_result: decision.accepted ? 'accepted' : 'rejected',
        local_reason: decision.accepted ? null : decision.reason,
        conditions_checked: [],
        awaiting_conditions: checks.length > 0 ? 1 : 0,
        synced: 0,
    });

    pendingChecks.value = checks;
    pendingScanId.value = checks.length > 0 ? clientScanId : null;
    pendingOutcomes.value = {};

    pendingCount.value = (await pendingScans()).length;

    void guarded(flush);
}

/** Door staff answered one check. The last answer releases the scan. */
async function answerCheck(
    key: string,
    outcome: 'confirmed' | 'refused',
): Promise<void> {
    pendingOutcomes.value = { ...pendingOutcomes.value, [key]: outcome };

    if (
        pendingChecks.value.every(
            (check) => pendingOutcomes.value[check.key] !== undefined,
        )
    ) {
        await releasePendingScan();
    }
}

/**
 * Hands the answers to the buffered scan and lets it upload. Called when the
 * checks are all answered and again when the next person is scanned — a
 * check left unanswered uploads as "nothing was checked", which is the
 * honest record of a door that moved on.
 */
async function releasePendingScan(): Promise<void> {
    const clientScanId = pendingScanId.value;

    pendingScanId.value = null;
    pendingChecks.value = [];

    if (clientScanId === null) {
        return;
    }

    const outcomes: ConditionOutcome[] = Object.entries(
        pendingOutcomes.value,
    ).map(([key, outcome]) => ({ key, outcome }));

    pendingOutcomes.value = {};

    await resolveConditions(clientScanId, outcomes);

    pendingCount.value = (await pendingScans()).length;

    void guarded(flush);
}

function submitManual(): void {
    const token = manualToken.value.trim();

    if (token !== '') {
        void scan(token);
        manualToken.value = '';
    }
}

onMounted(async () => {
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

    timer = window.setInterval(() => void sync(), pollSeconds.value * 1000);
    clock = window.setInterval(() => (now.value = new Date()), 10_000);
});

onUnmounted(() => {
    window.clearInterval(timer);
    window.clearInterval(clock);
});
</script>

<template>
    <div class="door">
        <header class="bar">
            <span class="brand">{{ $t('Konventix Entrance') }}</span>
            <span v-if="context" class="where">{{
                `${context.event.name} · ${context.checkpoint.name} · ${context.device.label}`
            }}</span>
            <span v-if="context" :class="['pill', stale ? 'pill-warn' : 'pill-ok']">
                {{ stale ? $t('Signature-only (feed stale)') : $t('Synced') }}
            </span>
            <span v-if="context && pendingCount > 0" class="pill pill-info">{{
                $t(':count buffered', { count: String(pendingCount) })
            }}</span>
        </header>

        <PairingScreen
            v-if="ready && context === null"
            :connecting="deviceToken !== null && !unreachable"
            :unreachable="unreachable"
            :revoked="revokedNotice"
            :invalid-link="invalidLink"
            :pair-failed="pairFailed"
            @pair="pair"
            @retry="sync"
        />

        <section v-else-if="ready" class="panel">
            <div
                v-if="lastDecision"
                :class="['verdict', lastDecision.accepted ? 'ok' : 'no']"
            >
                <strong>{{
                    lastDecision.accepted ? $t('ADMIT') : $t('REFUSE')
                }}</strong>
                <span v-if="!lastDecision.accepted" class="reason">{{
                    reasonSentence(lastDecision.reason)
                }}</span>
                <!-- No name is shown, and none can be: ADR-0033 keeps the
                     device PII-free, so the id is all the door has. -->
                <span v-if="lastDecision.admissionId" class="ref">{{
                    lastDecision.admissionId
                }}</span>
            </div>

            <!-- ADR-0066 §6.4: what this holder still has to show. Only a
                 `document_at_door` condition ever reaches a device, and a
                 refusal records a fact — it never turns the ADMIT above
                 into a REFUSE (T-8, ADR-0005). -->
            <div v-for="check in pendingChecks" :key="check.key" class="check">
                <strong>{{
                    $t('Document check — :label', { label: check.label })
                }}</strong>
                <span v-if="check.document_hint" class="hint">{{
                    check.document_hint
                }}</span>
                <div class="check-actions">
                    <button
                        class="btn btn-ok"
                        :aria-pressed="
                            pendingOutcomes[check.key] === 'confirmed'
                        "
                        @click="answerCheck(check.key, 'confirmed')"
                    >
                        {{ $t('Confirmed') }}
                    </button>
                    <button
                        class="btn btn-no"
                        :aria-pressed="pendingOutcomes[check.key] === 'refused'"
                        @click="answerCheck(check.key, 'refused')"
                    >
                        {{ $t('Refused') }}
                    </button>
                </div>
            </div>

            <input
                v-model="manualToken"
                class="field"
                :placeholder="$t('Scan or paste code')"
                autocomplete="off"
                @keyup.enter="submitManual"
            />
            <button class="btn" @click="submitManual">
                {{ $t('Check') }}
            </button>
        </section>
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
.bar {
    display: flex;
    gap: 0.5rem;
    align-items: center;
    padding: 0.75rem 1rem;
    border-bottom: 1px solid var(--border);
}
.brand {
    font-weight: 600;
    margin-right: auto;
}
.where {
    font-size: 0.8rem;
    color: var(--text-muted);
}
.pill {
    font-size: 0.75rem;
    padding: 0.15rem 0.6rem;
    border-radius: 999px;
}
.pill-ok {
    background: var(--success);
    color: var(--success-contrast);
}
.pill-warn {
    background: var(--danger-surface);
    color: var(--danger);
}
.pill-info {
    background: var(--surface-muted);
    color: var(--text);
}
.panel {
    padding: 1.25rem;
    max-width: 32rem;
    margin: 0 auto;
}
.field {
    display: block;
    width: 100%;
    margin: 0.5rem 0;
    padding: 0.75rem;
    font-size: 1rem;
    border-radius: var(--radius);
    border: 1px solid var(--border);
    background: var(--surface-raised);
    color: inherit;
}
.btn {
    width: 100%;
    padding: 0.85rem;
    font-size: 1rem;
    font-weight: 600;
    border: 0;
    border-radius: var(--radius);
    background: var(--accent);
    color: var(--on-accent);
}
/* Deliberately oversized: this is read at arm's length, at a door, by someone
   holding a scanner in the other hand. */
.verdict {
    padding: 1.5rem;
    border-radius: var(--radius-lg);
    margin-bottom: 1rem;
    text-align: center;
}
.verdict strong {
    display: block;
    font-size: 2rem;
    letter-spacing: 0.05em;
}
.verdict.ok {
    background: var(--success);
    color: var(--success-contrast);
}
.verdict.no {
    background: var(--danger);
    color: var(--danger-contrast);
}
.reason {
    display: block;
    margin-top: 0.35rem;
    font-size: 0.9rem;
}
.ref {
    display: block;
    margin-top: 0.5rem;
    font-size: 0.7rem;
    opacity: 0.7;
}
/* The document check, read at the same arm's length as the verdict. */
.check {
    padding: 1rem;
    margin-bottom: 1rem;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface-raised);
}
.check strong {
    display: block;
    font-size: 1.1rem;
}
.check .hint {
    display: block;
    margin-top: 0.25rem;
    font-size: 0.9rem;
    color: var(--text-muted);
}
.check-actions {
    display: flex;
    gap: 0.5rem;
    margin-top: 0.75rem;
}
.check-actions .btn {
    width: auto;
    flex: 1;
}
.btn-ok {
    background: var(--success);
    color: var(--success-contrast);
}
.btn-no {
    background: var(--danger);
    color: var(--danger-contrast);
}
</style>
