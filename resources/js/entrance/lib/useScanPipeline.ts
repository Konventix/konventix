import { computed, ref } from 'vue';
import { createDeduper } from './camera';
import { hasKnownEntry, outcomesFor, owedChecks } from './checks';
import type { OwedCheck } from './checks';
import { codeAction, isOversizedCode } from './codeAction';
import { checkedInKey, evaluateScan } from './evaluate';
import { playFeedback, setSoundEnabled, getSoundEnabled } from './feedback';
import { handoutWords, resolveHandout } from './handout';
import { operatorFields } from './nameTag';
import { pickupScanAction } from './pickup';
import {
    dropUnsyncedScan,
    enqueue,
    idbPort,
    pendingItems,
    releaseOrphanedAwaiting,
} from './queue';
import {
    allHistory,
    allRejected,
    markAllRejectedSeen,
    putHistory,
    resolveConditions,
} from './store';
import type { RejectedAfterSync, ScanHistoryEntry } from './store';
import { ticketReference } from './token';
import type { DoorLists } from './useDoorLists';
import type { DoorSession } from './useDoorSession';
import {
    buildVerdict,
    oversizedVerdict,
    pickupElsewhereVerdict,
    unrecordedVerdict,
} from './verdict';
import type { Verdict } from './verdict';

/** What the pipeline needs from the scanner UI: hand the camera back. */
export type CameraHandle = { resume(): void };

/**
 * A pickup QR handed to the pickup sheet (ADR-0087 point 6). `seq` grows with
 * every scan, so the same code scanned twice is still a new request.
 */
export type PickupScan = { code: string; seq: number };

/**
 * The scan pipeline: from a code (camera or wedge) to a verdict, a buffered
 * row and an upload request. Decides locally, records locally, uploads later;
 * the decision shown to door staff is never delayed on the network.
 */
export function useScanPipeline(
    session: DoorSession,
    camera: CameraHandle,
    lists: DoorLists,
) {
    /** What the door shows for the scan in front of it, and the sheets over the scanner. */
    const scanDirection = ref<'in' | 'out'>('in');
    const verdict = ref<Verdict | null>(null);
    const soundOn = ref(true);
    const rejected = ref<RejectedAfterSync[]>([]);
    const rejectedOpen = ref(false);
    /** The device's scan history (the undo strip's source); `reloadHistory` refreshes it. */
    const scanHistory = ref<ScanHistoryEntry[]>([]);
    /** The door search sheet is up (`useDoorSearch` opens and closes it). */
    const searchOpen = ref(false);
    /** The pickup sheet is up (`useDoorPickup` opens and closes it, ADR-0087 point 6). */
    const pickupOpen = ref(false);
    /** The pickup QR the sheet looks up next; null when the person types the code. */
    const pickupScan = ref<PickupScan | null>(null);
    let pickupSeq = 0;
    /** The checkpoint is a pickup point: the delta said so (`checkpoint.hands_over_pickups`). */
    const handsOverPickups = computed(
        () => session.context.value?.checkpoint.hands_over_pickups === true,
    );
    /** A scan is being decided and recorded: another code meanwhile is ignored. */
    let handling = false;

    /**
     * The one scan currently waiting for an answer to its document checks
     * (ADR-0066 §6.4).
     *
     * A scan with checks is buffered but held back from the upload until
     * staff answer or the next person is scanned: the outcome belongs to the
     * scan, and the server is idempotent per `client_scan_id`, so a scan
     * uploaded before the answer existed could never carry it afterwards.
     * Nothing is ever lost — the row is in IndexedDB from the moment it is
     * scanned; only its upload waits.
     */
    const pendingChecks = ref<OwedCheck[]>([]);
    const pendingScanId = ref<string | null>(null);
    const answers = ref<Record<string, 'confirmed' | 'refused'>>({});

    const rejectedUnseen = computed(
        () => rejected.value.filter((entry) => !entry.seen).length,
    );
    // The name tag and search sheets count: each must be up before focus moves
    // into it, so the wedge input does not pull focus back (camera keeps
    // running under them; `onCode` ignores what it reads).
    const overlayOpen = computed(
        () =>
            verdict.value !== null ||
            rejectedOpen.value ||
            lists.nameTagOpen.value ||
            searchOpen.value ||
            pickupOpen.value,
    );

    /** What is on screen for one scan and nothing of the device's stored data. */
    function resetTransient(): void {
        verdict.value = null;
        pendingChecks.value = [];
        pendingScanId.value = null;
        answers.value = {};
        rejected.value = [];
        scanHistory.value = [];
        rejectedOpen.value = false;
        searchOpen.value = false;
        pickupOpen.value = false;
        pickupScan.value = null;
        scanDirection.value = 'in';
    }

    session.onReset(resetTransient);

    // A reload strands rows that waited for an answer that only lived in
    // memory: let them go up as "nothing was checked".
    session.onHydrate(async () => {
        await releaseOrphanedAwaiting();
        rejected.value = await allRejected();
        scanHistory.value = await allHistory();
    });

    async function reloadHistory(): Promise<void> {
        const gen = session.generation.current();
        const history = await allHistory();

        // A wipe meanwhile: the store belongs to the next pairing.
        if (session.generation.isCurrent(gen)) {
            scanHistory.value = history;
        }
    }

    /** Folds what the server refused after the fact into the list, newest first. */
    function mergeRejected(entries: RejectedAfterSync[]): void {
        if (entries.length === 0) {
            return;
        }

        const known = new Set(rejected.value.map((r) => r.client_scan_id));

        rejected.value = [
            ...entries.filter((r) => !known.has(r.client_scan_id)),
            ...rejected.value,
        ];
    }

    session.onFlushed((outcome) => {
        mergeRejected(outcome.rejectedAfterSync);
        // Uploaded rows are marked synced.
        void reloadHistory().catch(console.error);
    });

    /** Loads the operator's sound preference; call before the session starts. */
    async function loadSound(): Promise<void> {
        soundOn.value = await getSoundEnabled();
    }

    /**
     * Decides locally, records locally, uploads later. Every code either
     * becomes a verdict or hands the camera back: a scanner that paused
     * itself for a code we dropped would leave the door deaf.
     */
    async function onCode(raw: string): Promise<void> {
        const code = raw.trim();
        const pickup = pickupScanAction(code, {
            handsOverPickups: handsOverPickups.value,
        });

        // The pickup sheet takes pickup QRs while it is up and nothing else.
        if (pickupOpen.value) {
            if (pickup === 'open') {
                pickupScan.value = { code, seq: ++pickupSeq };
            }

            // Every code either becomes an answer or hands the camera back.
            camera.resume();

            return;
        }

        const action =
            code === '' || lists.nameTagOpen.value || searchOpen.value
                ? 'ignore'
                : codeAction(verdict.value?.kind ?? null, handling);

        if (action === 'ignore') {
            // With a verdict open the scanner is resumed when it closes;
            // without one the code (empty, or one that arrived mid-scan) must
            // not leave the scanner paused. A scan in flight resumes it itself
            // if it ends with no verdict.
            if (verdict.value === null && !handling) {
                camera.resume();
            }

            return;
        }

        handling = true;

        try {
            if (action === 'close-and-process') {
                await closeVerdict();
            }

            if (pickup === 'not-pickup') {
                await scan(code);
            } else {
                await pickupCode(code, pickup);
            }
        } catch (error) {
            console.error(error);
        } finally {
            handling = false;

            if (verdict.value === null) {
                camera.resume();
            }
        }
    }

    /**
     * A pickup QR (ADR-0087 point 6) is never a ticket scan: it is not
     * evaluated, not enqueued and not written to the history, so neither the
     * code nor anything of the order reaches the device's store. At a pickup
     * point it opens the pickup sheet with the code; anywhere else the door
     * says where the goods are handed over.
     */
    async function pickupCode(
        code: string,
        pickup: 'open' | 'refuse',
    ): Promise<void> {
        // Whoever was on screen a moment ago is behind this guest.
        await releasePendingScan();

        if (pickup === 'open') {
            pickupScan.value = { code, seq: ++pickupSeq };
            pickupOpen.value = true;

            return;
        }

        const direction = scanDirection.value;

        verdict.value = pickupElsewhereVerdict(direction, crypto.randomUUID());
        playFeedback('refuse', soundOn.value);

        if (direction === 'out') {
            scanDirection.value = 'in';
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
        const gen = session.generation.current();
        const superseded = (): boolean => !session.generation.isCurrent(gen);

        // Whoever was on screen a moment ago is behind the person now at the
        // door: release their scan with whatever was answered (ADR-0066), so a
        // check nobody got round to never holds a buffer back.
        await releasePendingScan();

        const direction = scanDirection.value;

        // Not a ticket, and not storable: the server refuses a whole batch
        // that carries a token this long, which would block everything queued
        // behind it. Answered here, never enqueued.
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
        // The name tag as it is at the moment of the scan (spec §6.2).
        const operator = operatorFields(lists.nameTag.value);
        const decision = evaluateScan(
            code,
            session.localState(),
            at,
            direction,
        );

        // Entry checks are owed on the way in only: the ticket's ADR-0066
        // checks plus the event-wide list, `first_entry` ones dropped when an
        // earlier entry is known (feed or this device's own history; this
        // scan's own row is written after `enqueue`, so it never counts).
        const owed: OwedCheck[] =
            decision.accepted && direction === 'in'
                ? owedChecks(
                      session.conditionsByAdmission.value.get(
                          decision.admissionId,
                      ) ?? [],
                      lists.eventChecks.value,
                      // The history is only read when a first_entry check exists.
                      lists.eventChecks.value.some(
                          (c) => c.scope === 'first_entry',
                      ) &&
                          hasKnownEntry(
                              decision.admissionId,
                              lists.feedEntered.value,
                              await allHistory().catch((error) => {
                                  // Unreadable history: ask the first-entry checks again.
                                  console.error(error);

                                  return [];
                              }),
                          ),
                  )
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
                    ...operator,
                },
                idbPort,
                {
                    result: decision.accepted ? 'accepted' : 'rejected',
                    reason: decision.accepted ? null : decision.reason,
                    awaiting: owed.length > 0,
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
            // Remembered immediately so a second scan at THIS lane is caught
            // even before the delta has told the others.
            session.checkedIn.value.add(
                checkedInKey(
                    decision.admissionId,
                    session.reentryPolicy.value,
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

            await reloadHistory().catch(console.error);
        }

        if (superseded()) {
            await dropUnsyncedScan(clientScanId);

            return;
        }

        pendingChecks.value = owed;
        pendingScanId.value = owed.length > 0 ? clientScanId : null;
        answers.value = {};

        verdict.value = buildVerdict({
            decision,
            direction,
            checks: owed,
            ticketType: null,
            // A scan carries ids only: the crew list tells a crew ticket, the
            // table's agreement tells the rest (#759).
            handout: handoutWords(
                resolveHandout(session.badgeHandouts.value, {
                    crew:
                        decision.admissionId !== null &&
                        session.crewAdmissions.value.has(decision.admissionId),
                    typeName: null,
                }),
            ),
            clientScanId,
        });
        playFeedback(decision.accepted ? 'accept' : 'refuse', soundOn.value);

        if (direction === 'out') {
            scanDirection.value = 'in'; // OUT is a one-shot: never leave the lane switched
        }

        session.pendingCount.value = (await pendingItems()).length;
        void session.guarded(session.requestFlush);
    }

    /** Door staff answered one check. The scan is released on Continue/close. */
    function answerCheck(key: string, outcome: 'confirmed' | 'refused'): void {
        answers.value = { ...answers.value, [key]: outcome };
    }

    /**
     * Hands the answers to the buffered scan and lets it upload. Called when
     * the verdict is closed and again when the next person is scanned — a
     * check left unanswered uploads as "nothing was checked", which is the
     * honest record of a door that moved on. Safe to call twice: the first
     * call clears the id before it awaits anything.
     */
    async function releasePendingScan(): Promise<void> {
        const clientScanId = pendingScanId.value;
        const owed = pendingChecks.value;

        pendingScanId.value = null;
        pendingChecks.value = [];

        if (clientScanId === null) {
            return;
        }

        const outcomes = outcomesFor(owed, answers.value);

        answers.value = {};

        await resolveConditions(clientScanId, outcomes);

        session.pendingCount.value = (await pendingItems()).length;

        void session.guarded(session.requestFlush);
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
        rejected.value = rejected.value.map((entry) => ({
            ...entry,
            seen: true,
        }));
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

    return {
        scanDirection,
        verdict,
        answers,
        pendingChecks,
        pendingScanId,
        soundOn,
        rejected,
        scanHistory,
        reloadHistory,
        rejectedOpen,
        searchOpen,
        pickupOpen,
        pickupScan,
        handsOverPickups,
        rejectedUnseen,
        overlayOpen,
        loadSound,
        onCode,
        onOverlayCode,
        scan,
        answerCheck,
        releasePendingScan,
        closeVerdict,
        openRejected,
        closeRejected,
        toggleSound,
        mergeRejected,
    };
}

export type ScanPipeline = ReturnType<typeof useScanPipeline>;
