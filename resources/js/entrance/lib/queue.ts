import * as store from './store';
import type {
    BufferedScan,
    RejectedAfterSync,
    ScanHistoryEntry,
} from './store';
import type { EntranceApi, ScanSubmission } from './sync';
import { DeviceRejectedError } from './sync';

export const BATCH_SIZE = 500;

/** Spec 5.4 body; slice 5 gives it behaviour. Declared now so the contract type is whole. */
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
        throw new Error('cancellations are queued from slice 5');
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
 * Undo on a scan that never left the device (spec 6.6): forget it locally,
 * send nothing. A synced scan is not touched here — that is a cancellation.
 */
export async function dropUnsyncedScan(
    clientScanId: string,
    port: QueuePort = idbPort,
): Promise<boolean> {
    const existing = await port.getScan(clientScanId);

    if (existing === undefined || existing.synced === 1) {
        return false;
    }

    await port.deleteScan(clientScanId);
    await port.deleteHistory(clientScanId);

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
    api: Pick<EntranceApi, 'submitScans'>,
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
    };

    for (let from = 0; from < ready.length; from += BATCH_SIZE) {
        const chunk = ready.slice(from, from + BATCH_SIZE);
        const byId = new Map(chunk.map((scan) => [scan.client_scan_id, scan]));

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
        await port.markHistorySynced([...answered]);
        outcome.sent += answered.size;
    }

    return outcome;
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
