import * as store from './store';
import type {
    BufferedScan,
    RejectedAfterSync,
    ScanHistoryEntry,
} from './store';
import type { EntranceApi, ScanSubmission } from './sync';
import { DeviceRejectedError, EntranceApiError } from './sync';

export const BATCH_SIZE = 500;

/** Spec 5.4 body of one undo request (POST /api/entrance/cancellations). */
export type CancelSubmission = {
    client_cancel_id: string;
    client_scan_id: string;
    requested_at: string;
    operator_user_id?: string | null;
    operator_label?: string | null;
};

export type QueueItem =
    | ({ type: 'scan' } & ScanSubmission)
    | ({ type: 'cancel' } & CancelSubmission);

export type FlushOutcome = {
    sent: number;
    rejectedAfterSync: RejectedAfterSync[];
    failed: boolean;
    /** Cancellations the server accepted in this pass. */
    cancelled: number;
    /** `client_scan_id`s whose cancellation the server refused: the entry still counts. */
    refusedCancellations: string[];
};

/** Storage seam: IndexedDB in the app, a Map in tests (Vitest runs in node, no IndexedDB). */
export interface QueuePort {
    allScans(): Promise<BufferedScan[]>;
    getScan(id: string): Promise<BufferedScan | undefined>;
    putScan(scan: BufferedScan): Promise<unknown>;
    deleteScan(id: string): Promise<unknown>;
    markSynced(ids: string[]): Promise<void>;
    getHistory(id: string): Promise<ScanHistoryEntry | undefined>;
    markHistorySynced(ids: string[]): Promise<void>;
    deleteHistory(id: string): Promise<unknown>;
    putRejected(entry: RejectedAfterSync): Promise<unknown>;
    allCancels(): Promise<CancelSubmission[]>;
    putCancel(cancel: CancelSubmission): Promise<unknown>;
    deleteCancel(id: string): Promise<unknown>;
    markHistoryCancelled(id: string, cancelled: boolean): Promise<void>;
}

export const idbPort: QueuePort = {
    allScans: store.allScans,
    getScan: store.getScan,
    putScan: store.bufferScan,
    deleteScan: store.deleteScan,
    markSynced: store.markSynced,
    getHistory: store.getHistory,
    markHistorySynced: store.markHistorySynced,
    deleteHistory: store.deleteHistory,
    putRejected: store.putRejected,
    allCancels: store.allCancels,
    putCancel: store.putCancel,
    deleteCancel: store.deleteCancel,
    markHistoryCancelled: store.markHistoryCancelled,
};

export async function enqueue(
    item: QueueItem,
    port: QueuePort = idbPort,
    local: {
        result?: 'accepted' | 'rejected';
        reason?: string | null;
        awaiting?: boolean;
    } = {},
): Promise<void> {
    if (item.type === 'cancel') {
        await port.putCancel({
            client_cancel_id: item.client_cancel_id,
            client_scan_id: item.client_scan_id,
            requested_at: item.requested_at,
            operator_user_id: item.operator_user_id,
            operator_label: item.operator_label,
        });

        return;
    }

    const itemLabel = cappedLabel(item.operator_label);

    await port.putScan({
        client_scan_id: item.client_scan_id,
        token: item.token,
        scanned_at: item.scanned_at,
        direction: item.direction,
        local_result: local.result ?? 'accepted',
        local_reason: local.reason ?? null,
        conditions_checked: item.conditions_checked,
        awaiting_conditions: local.awaiting === true ? 1 : 0,
        ...(item.operator_user_id
            ? { operator_user_id: item.operator_user_id }
            : {}),
        ...(itemLabel ? { operator_label: itemLabel } : {}),
        synced: 0,
    });
}

/**
 * Undo on a scan that never left the device (spec 6.6): forget the scan
 * locally, keep its history row marked cancelled, send nothing. A synced scan is not touched here — that is a cancellation.
 */
export async function dropUnsyncedScan(
    clientScanId: string,
    port: QueuePort = idbPort,
): Promise<boolean> {
    const existing = await port.getScan(clientScanId);

    if (
        existing === undefined ||
        existing.synced === 1 ||
        existing.attempted === 1
    ) {
        return false;
    }

    await port.deleteScan(clientScanId);
    // Keep the history row as a tombstone: `undoCandidate` must not fall back
    // to the previous guest. Synced, so nothing counts it as owed.
    await port.markHistoryCancelled(clientScanId, true);
    await port.markHistorySynced([clientScanId]);

    return true;
}

/** Locale-independent order: ISO timestamps and ULIDs sort correctly as plain strings. */
function compare(a: string, b: string): number {
    return a < b ? -1 : a > b ? 1 : 0;
}

/**
 * The server refuses a label over 60 characters and 422s the whole batch, so
 * the door trims and caps it before it is stored (same poison-batch pattern
 * as the code length refusal). Blank becomes absent.
 */
export const OPERATOR_LABEL_MAX = 60;

export function cappedLabel(
    label: string | null | undefined,
): string | undefined {
    const capped = Array.from((label ?? '').trim())
        .slice(0, OPERATOR_LABEL_MAX)
        .join('')
        .trim();

    return capped === '' ? undefined : capped;
}

function submissionOf(scan: BufferedScan): ScanSubmission {
    const label = cappedLabel(scan.operator_label);

    return {
        token: scan.token,
        client_scan_id: scan.client_scan_id,
        scanned_at: scan.scanned_at,
        direction: scan.direction,
        conditions_checked: scan.conditions_checked ?? [],
        ...(scan.operator_user_id
            ? { operator_user_id: scan.operator_user_id }
            : {}),
        ...(label ? { operator_label: label } : {}),
    };
}

/**
 * Uploads what is ready, oldest first, and reads the server's verdict on each
 * scan instead of assuming it (spec 5.3). The server is authoritative; the
 * door only reports what it did.
 *
 * - accepted (also a replayed duplicate): synced.
 * - rejected after the door admitted it: synced AND listed, so someone looks.
 * - rejected after the door refused it: synced only; staff already saw red.
 * - no answer for a scan: stays queued.
 * - network error: everything of this chunk stays queued, later chunks too.
 * - DeviceRejectedError (401) is rethrown: it is not "offline", it is "wipe".
 */
export async function flush(
    api: Pick<EntranceApi, 'submitScans' | 'submitCancellations'>,
    port: QueuePort = idbPort,
): Promise<FlushOutcome> {
    const ready = (await port.allScans())
        .filter((scan) => scan.synced === 0 && scan.awaiting_conditions !== 1)
        .sort(
            (a, b) =>
                compare(a.scanned_at, b.scanned_at) ||
                compare(a.client_scan_id, b.client_scan_id),
        );

    const outcome: FlushOutcome = {
        sent: 0,
        rejectedAfterSync: [],
        failed: false,
        cancelled: 0,
        refusedCancellations: [],
    };
    const rejectedIds = new Set<string>();

    // A cancellation whose scan the server already answered goes before this
    // pass's scans: it may predate a rescan of the same admission, which
    // `once_only` would otherwise refuse while the old row still stands.
    await flushCancellations(api, port, outcome, rejectedIds, true);

    if (outcome.failed) {
        return outcome;
    }

    for (let from = 0; from < ready.length; from += BATCH_SIZE) {
        const planned = ready.slice(from, from + BATCH_SIZE);
        const chunk: BufferedScan[] = [];

        // Re-read each row: an undo may have dropped it while an earlier chunk
        // was on the network, and writing the snapshot back would resurrect it.
        for (const scan of planned) {
            const current = await port.getScan(scan.client_scan_id);

            if (current === undefined) {
                continue;
            }

            const marked: BufferedScan = { ...current, attempted: 1 };
            await port.putScan(marked);
            chunk.push(marked);
        }

        if (chunk.length === 0) {
            continue;
        }

        const byId = new Map(chunk.map((scan) => [scan.client_scan_id, scan]));

        // From here on the server may have written the chunk even if the
        // answer never arrives, so a local drop would risk a phantom entry.
        let response;

        try {
            response = await api.submitScans(chunk.map(submissionOf));
        } catch (error) {
            if (error instanceof DeviceRejectedError) {
                throw error;
            }

            outcome.failed = true;

            return outcome;
        }

        const answered = new Set<string>();

        for (const result of response.results) {
            const scan = byId.get(result.client_scan_id);

            if (scan === undefined || answered.has(result.client_scan_id)) {
                continue;
            }

            answered.add(result.client_scan_id);

            if (result.result === 'rejected') {
                rejectedIds.add(result.client_scan_id);
            }

            if (
                result.result === 'rejected' &&
                scan.local_result === 'accepted'
            ) {
                const entry: RejectedAfterSync = {
                    client_scan_id: result.client_scan_id,
                    ticket_reference:
                        (await port.getHistory(result.client_scan_id))
                            ?.ticket_reference ?? null,
                    reason_code: result.reason_code,
                    at: new Date().toISOString(),
                    seen: false,
                };

                await port.putRejected(entry);
                outcome.rejectedAfterSync.push(entry);
            }
        }

        await port.markSynced([...answered]);

        for (const id of answered) {
            if (rejectedIds.has(id)) {
                const row = await port.getScan(id);

                if (row !== undefined) {
                    await port.putScan({ ...row, rejected_by_server: 1 });
                }
            }
        }

        await port.markHistorySynced([...answered]);
        outcome.sent += answered.size;
    }

    if (!outcome.failed) {
        await flushCancellations(api, port, outcome, rejectedIds);
    }

    return outcome;
}

/**
 * Cancellations, oldest request first, and only once their scan is answered:
 * the server says `not_found` to a scan it has not seen. `flush` calls this
 * twice, before the scans (cancels of scans answered in an earlier pass) and
 * after them (cancels of scans answered in this pass). A cancellation whose
 * scan was rejected has nothing to undo.
 */
async function flushCancellations(
    api: Pick<EntranceApi, 'submitCancellations'>,
    port: QueuePort,
    outcome: FlushOutcome,
    rejectedIds: Set<string>,
    early = false,
): Promise<void> {
    const queued = (await port.allCancels()).sort(
        (a, b) =>
            compare(a.requested_at, b.requested_at) ||
            compare(a.client_cancel_id, b.client_cancel_id),
    );

    if (queued.length === 0) {
        return;
    }

    const scans = await port.allScans();
    const pending = new Set(
        scans
            .filter((scan) => scan.synced === 0)
            .map((scan) => scan.client_scan_id),
    );
    // Refused by the server in an earlier pass: nothing to undo either.
    const refusedEarlier = new Set(
        scans
            .filter((scan) => scan.rejected_by_server === 1)
            .map((scan) => scan.client_scan_id),
    );
    const ready: CancelSubmission[] = [];

    for (const cancel of queued) {
        if (
            rejectedIds.has(cancel.client_scan_id) ||
            refusedEarlier.has(cancel.client_scan_id)
        ) {
            await port.deleteCancel(cancel.client_cancel_id);

            continue;
        }

        if (!pending.has(cancel.client_scan_id)) {
            ready.push(cancel);
        }
    }

    for (let from = 0; from < ready.length; from += BATCH_SIZE) {
        const chunk = ready.slice(from, from + BATCH_SIZE);
        let response;

        try {
            response = await api.submitCancellations(chunk);
        } catch (error) {
            if (error instanceof DeviceRejectedError) {
                throw error;
            }

            // A server error in the early pass must not hold the scans back:
            // the cancels stay queued and the scans go up as usual.
            if (early && error instanceof EntranceApiError) {
                return;
            }

            outcome.failed = true;

            return;
        }

        for (const result of response.results) {
            const item = chunk.find(
                (c) => c.client_cancel_id === result.client_cancel_id,
            );

            if (item === undefined) {
                continue;
            }

            await port.deleteCancel(item.client_cancel_id);

            if (result.result === 'cancelled') {
                outcome.cancelled += 1;

                continue;
            }

            // The server already has it cancelled: the goal is reached.
            if (result.reason === 'already_cancelled') {
                outcome.cancelled += 1;

                continue;
            }

            // The server still counts the entry: report it, and let the app put the local accept back.
            const entry: RejectedAfterSync = {
                client_scan_id: item.client_scan_id,
                ticket_reference:
                    (await port.getHistory(item.client_scan_id))
                        ?.ticket_reference ?? null,
                reason_code: `cancel_${result.reason ?? 'not_found'}`,
                at: new Date().toISOString(),
                seen: false,
            };

            await port.putRejected(entry);
            await port.markHistoryCancelled(item.client_scan_id, false);
            outcome.rejectedAfterSync.push(entry);
            outcome.refusedCancellations.push(item.client_scan_id);
        }
    }
}

export type UndoOutcome = 'dropped' | 'queued';

/**
 * Undo of a check-in by `client_scan_id` (search check-ins have an empty
 * token, so the token is never the key). A scan that never started uploading
 * is forgotten locally; anything else gets a cancellation queued behind it.
 */
export async function requestUndo(
    clientScanId: string,
    operator: {
        operator_user_id?: string | null;
        operator_label?: string | null;
    },
    port: QueuePort = idbPort,
): Promise<UndoOutcome> {
    if (await dropUnsyncedScan(clientScanId, port)) {
        return 'dropped';
    }

    // Capped like a scan's label: the server 422s the whole batch otherwise.
    const label = cappedLabel(operator.operator_label);

    await enqueue(
        {
            type: 'cancel',
            client_cancel_id: crypto.randomUUID(),
            client_scan_id: clientScanId,
            requested_at: new Date().toISOString(),
            operator_user_id: operator.operator_user_id ?? null,
            operator_label: label ?? null,
        },
        port,
    );
    await port.markHistoryCancelled(clientScanId, true);

    return 'queued';
}

/**
 * Everything still owed to the server, for the pending counter: scans that are
 * ready to upload (oldest first), then queued cancellations.
 */
export async function pendingItems(
    port: QueuePort = idbPort,
): Promise<QueueItem[]> {
    const scans = (await port.allScans())
        .filter((scan) => scan.synced === 0 && scan.awaiting_conditions !== 1)
        .sort(
            (a, b) =>
                compare(a.scanned_at, b.scanned_at) ||
                compare(a.client_scan_id, b.client_scan_id),
        );
    const cancels = (await port.allCancels()).sort(
        (a, b) =>
            compare(a.requested_at, b.requested_at) ||
            compare(a.client_cancel_id, b.client_cancel_id),
    );

    return [
        ...scans.map((scan): QueueItem => ({
            type: 'scan',
            ...submissionOf(scan),
        })),
        ...cancels.map((cancel): QueueItem => ({ type: 'cancel', ...cancel })),
    ];
}

/**
 * Hydrate-time repair. A row with `awaiting_conditions === 1` is waiting for
 * an answer that only lived in memory; after a reload nothing would ever
 * release it. It becomes uploadable with `conditions_checked` empty: the
 * server accepts only 'confirmed' | 'refused' per key, and both count as
 * answered (OwedDoorChecks), so an empty list is the one honest "not
 * answered" and the checks stay owed on the holder's next scan.
 * Returns how many rows were released.
 */
export async function releaseOrphanedAwaiting(
    port: QueuePort = idbPort,
): Promise<number> {
    const orphans = (await port.allScans()).filter(
        (scan) => scan.synced === 0 && scan.awaiting_conditions === 1,
    );

    for (const scan of orphans) {
        await port.putScan({
            ...scan,
            conditions_checked: [],
            awaiting_conditions: 0,
        });
    }

    return orphans.length;
}
