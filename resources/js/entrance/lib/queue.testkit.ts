import { vi } from 'vitest';
import type { CancelSubmission, QueuePort } from './queue';
import type {
    BufferedScan,
    RejectedAfterSync,
    ScanHistoryEntry,
} from './store';
import type { ScanResult, SyncResponse } from './sync';

export function scan(
    id: string,
    at = '2026-09-30T10:00:00Z',
    overrides: Partial<BufferedScan> = {},
): BufferedScan {
    return {
        client_scan_id: id,
        token: `KVX1.k.${id}.sig`,
        scanned_at: at,
        direction: 'in',
        local_result: 'accepted',
        local_reason: null,
        conditions_checked: [],
        awaiting_conditions: 0,
        synced: 0,
        ...overrides,
    };
}

export function history(id: string, reference = 'AB12-CD34'): ScanHistoryEntry {
    return {
        client_scan_id: id,
        admission_id: `adm-${id}`,
        ticket_reference: reference,
        token: `KVX1.k.${id}.sig`,
        direction: 'in',
        scanned_at: '2026-09-30T10:00:00Z',
        accepted: true,
        synced: false,
    };
}

export function memoryPort(
    scans: BufferedScan[] = [],
    entries: ScanHistoryEntry[] = [],
    cancels: CancelSubmission[] = [],
) {
    const rows = new Map(scans.map((s) => [s.client_scan_id, s]));
    const hist = new Map(entries.map((h) => [h.client_scan_id, h]));
    const queued = new Map(cancels.map((c) => [c.client_cancel_id, c]));
    const rejected: RejectedAfterSync[] = [];

    const port: QueuePort = {
        allScans: async () => [...rows.values()],
        getScan: async (id) => rows.get(id),
        putScan: async (s) => void rows.set(s.client_scan_id, s),
        deleteScan: async (id) => void rows.delete(id),
        markSynced: async (ids) =>
            ids.forEach((id) => {
                const r = rows.get(id);

                if (r) {
                    rows.set(id, { ...r, synced: 1 });
                }
            }),
        getHistory: async (id) => hist.get(id),
        markHistorySynced: async (ids) =>
            ids.forEach((id) => {
                const r = hist.get(id);

                if (r) {
                    hist.set(id, { ...r, synced: true });
                }
            }),
        deleteHistory: async (id) => void hist.delete(id),
        putRejected: async (r) => void rejected.push(r),
        allCancels: async () => [...queued.values()],
        putCancel: async (c) => void queued.set(c.client_cancel_id, c),
        deleteCancel: async (id) => void queued.delete(id),
        markHistoryCancelled: async (id, cancelled) => {
            const r = hist.get(id);

            if (r) {
                hist.set(
                    id,
                    cancelled
                        ? { ...r, cancelled: true }
                        : { ...r, cancelled: undefined },
                );
            }
        },
    };

    return { port, rows, hist, queued, rejected };
}

export function apiAnswering(results: (ids: string[]) => ScanResult[]) {
    const submitScans = vi.fn(
        async (
            sent: Array<{ client_scan_id: string }>,
        ): Promise<SyncResponse> => {
            const list = results(sent.map((s) => s.client_scan_id));

            return { results: list, accepted: 0, rejected: 0, duplicates: 0 };
        },
    );

    return { api: { submitScans } as never, submitScans };
}

export const accepted = (id: string): ScanResult => ({
    client_scan_id: id,
    result: 'accepted',
    reason_code: null,
    duplicate: false,
});
export const rejectedBy = (id: string, reason: string): ScanResult => ({
    client_scan_id: id,
    result: 'rejected',
    reason_code: reason,
    duplicate: false,
});
