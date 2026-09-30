import { describe, expect, it, vi } from 'vitest';
import {
    dropUnsyncedScan,
    enqueue,
    flush,
    pendingItems,
    requestUndo,
} from './queue';
import type { CancelSubmission } from './queue';
import {
    accepted,
    history,
    memoryPort,
    rejectedBy,
    scan,
} from './queue.testkit';
import { DeviceRejectedError, EntranceApiError } from './sync';
import type { CancelResult, ScanResult } from './sync';
import { undoCandidate } from './undo';

function cancel(scanId: string, at = '2026-10-16T10:01:00Z'): CancelSubmission {
    return {
        client_cancel_id: `c-${scanId}`,
        client_scan_id: scanId,
        requested_at: at,
    };
}

const cancelled = (item: CancelSubmission): CancelResult => ({
    client_cancel_id: item.client_cancel_id,
    result: 'cancelled',
    reason: null,
});

function fakeApi(
    opts: {
        scans?: (ids: string[]) => ScanResult[];
        cancels?: (items: CancelSubmission[]) => CancelResult[];
        scansThrow?: Error;
        cancelsThrow?: Error;
    } = {},
) {
    const calls: string[] = [];
    const submitScans = vi.fn(
        async (sent: Array<{ client_scan_id: string }>) => {
            calls.push(`scans:${sent.map((s) => s.client_scan_id).join(',')}`);

            if (opts.scansThrow) {
                throw opts.scansThrow;
            }

            const ids = sent.map((s) => s.client_scan_id);

            return {
                results: (opts.scans ?? ((x) => x.map(accepted)))(ids),
                accepted: 0,
                rejected: 0,
                duplicates: 0,
            };
        },
    );
    const submitCancellations = vi.fn(async (items: CancelSubmission[]) => {
        calls.push(`cancels:${items.map((c) => c.client_cancel_id).join(',')}`);

        if (opts.cancelsThrow) {
            throw opts.cancelsThrow;
        }

        return {
            results: (opts.cancels ?? ((x) => x.map(cancelled)))(items),
            cancelled: 0,
            refused: 0,
        };
    });

    return {
        api: { submitScans, submitCancellations } as never,
        calls,
        submitScans,
        submitCancellations,
    };
}

describe('cancellation queue', () => {
    it('enqueue stores a cancellation (it no longer throws)', async () => {
        const { port, queued } = memoryPort();

        await enqueue({ type: 'cancel', ...cancel('s1') }, port);

        expect([...queued.keys()]).toEqual(['c-s1']);
        expect(queued.get('c-s1')).not.toHaveProperty('type');
    });

    it('sends the scan before its cancellation, whatever order they were queued in', async () => {
        const { port } = memoryPort();
        await enqueue({ type: 'cancel', ...cancel('s1') }, port);
        await enqueue(
            {
                type: 'scan',
                token: 't',
                client_scan_id: 's1',
                scanned_at: '2026-10-16T10:00:00Z',
                direction: 'in',
                conditions_checked: [],
            },
            port,
        );
        const { api, calls } = fakeApi();

        await flush(api, port);

        // Derivation: one pass = scans first, then the cancellations behind them.
        expect(calls).toEqual(['scans:s1', 'cancels:c-s1']);
        expect(await pendingItems(port)).toEqual([]);
    });

    it('sends an earlier-answered cancellation before a later rescan of the same admission', async () => {
        const { port } = memoryPort(
            [
                scan('s1', '2026-10-16T10:00:00Z', { synced: 1 }),
                scan('s2', '2026-10-16T10:02:00Z'),
            ],
            [],
            [cancel('s1', '2026-10-16T10:01:00Z')],
        );
        const { api, calls } = fakeApi();

        await flush(api, port);

        expect(calls).toEqual(['cancels:c-s1', 'scans:s2']);
    });

    it('keeps cancellations queued on a server error in the early pass and still uploads the scans', async () => {
        const { port, queued } = memoryPort(
            [
                scan('s1', '2026-10-16T10:00:00Z', { synced: 1 }),
                scan('s2', '2026-10-16T10:02:00Z'),
            ],
            [],
            [cancel('s1', '2026-10-16T10:01:00Z')],
        );
        const { api, submitScans } = fakeApi({
            cancelsThrow: new EntranceApiError('boom', 500),
        });

        const outcome = await flush(api, port);

        expect(submitScans).toHaveBeenCalledTimes(1);
        expect(outcome.sent).toBe(1);
        expect([...queued.keys()]).toEqual(['c-s1']);
    });

    it('holds a cancellation back while its scan is still queued (upload failed)', async () => {
        const { port } = memoryPort([scan('s1')], [], [cancel('s1')]);
        const { api, submitCancellations } = fakeApi({
            scansThrow: new TypeError('offline'),
        });

        const outcome = await flush(api, port);

        expect(outcome.failed).toBe(true);
        expect(submitCancellations).not.toHaveBeenCalled();
        expect((await pendingItems(port)).map((i) => i.type)).toEqual([
            'scan',
            'cancel',
        ]);
    });

    it('holds a cancellation back when the server left its scan unanswered', async () => {
        const { port } = memoryPort([scan('s1')], [], [cancel('s1')]);
        const { api, submitCancellations } = fakeApi({ scans: () => [] });

        await flush(api, port);

        expect(submitCancellations).not.toHaveBeenCalled();
    });

    it('drops an unsynced, never-attempted scan locally and sends nothing', async () => {
        const { port, rows, hist } = memoryPort([scan('s1')], [history('s1')]);

        expect(await requestUndo('s1', {}, port)).toBe('dropped');
        expect(rows.has('s1')).toBe(false);
        expect(hist.get('s1')).toMatchObject({ cancelled: true, synced: true });

        const { api, calls } = fakeApi();
        await flush(api, port);
        expect(calls).toEqual([]);
    });

    it('keeps the strip from falling back to the previous guest after a local drop', async () => {
        const older = {
            ...history('s0', 'OLD0-0000'),
            scanned_at: '2026-10-16T10:00:00Z',
        };
        const newer = {
            ...history('s1', 'NEW1-1111'),
            scanned_at: '2026-10-16T10:01:00Z',
        };
        const { port, hist } = memoryPort(
            [scan('s0', older.scanned_at, { synced: 1 }), scan('s1')],
            [older, newer],
        );
        const now = new Date('2026-10-16T10:02:00Z');

        expect(undoCandidate([...hist.values()], now)?.client_scan_id).toBe(
            's1',
        );
        expect(await requestUndo('s1', {}, port)).toBe('dropped');
        expect(undoCandidate([...hist.values()], now)).toBeNull();
        expect(await pendingItems(port)).toEqual([]);
    });

    it('marks a scan attempted when its chunk is sent, so a lost answer cannot be dropped later', async () => {
        const { port, rows } = memoryPort([scan('s1')], [history('s1')]);

        await flush(
            fakeApi({ scansThrow: new TypeError('response lost') }).api,
            port,
        );

        expect(rows.get('s1')?.attempted).toBe(1);
        expect(await dropUnsyncedScan('s1', port)).toBe(false);
        expect(await requestUndo('s1', { operator_label: 'Kim' }, port)).toBe(
            'queued',
        );

        const { api, calls } = fakeApi();
        await flush(api, port);
        // The retried scan lands first (duplicate or new, either is fine), then the undo.
        expect(calls[0]).toBe('scans:s1');
        expect(calls[1]).toMatch(/^cancels:/);
    });

    it('queues a cancellation for a synced scan and marks its history entry', async () => {
        const { port, queued, hist } = memoryPort(
            [scan('s1', undefined, { synced: 1 })],
            [history('s1')],
        );

        expect(
            await requestUndo('s1', { operator_user_id: '01USER' }, port),
        ).toBe('queued');

        const item = [...queued.values()][0];
        expect(item).toMatchObject({
            client_scan_id: 's1',
            operator_user_id: '01USER',
        });
        expect(item.client_cancel_id).toBeTruthy();
        expect(hist.get('s1')?.cancelled).toBe(true);
    });

    it('discards the cancellation of a scan the server rejected', async () => {
        const { port, queued } = memoryPort([scan('s1')], [], [cancel('s1')]);
        const { api, submitCancellations } = fakeApi({
            scans: (ids) =>
                ids.map((id) => rejectedBy(id, 'reentry_not_permitted')),
        });

        await flush(api, port);

        expect(submitCancellations).not.toHaveBeenCalled();
        expect(queued.size).toBe(0);
    });

    it('moves a refused cancellation to the rejected-afterwards list, restores the history entry and reports the scan', async () => {
        const { port, queued, rejected, hist } = memoryPort(
            [scan('s1', undefined, { synced: 1 })],
            [{ ...history('s1'), cancelled: true }],
            [cancel('s1')],
        );
        const { api } = fakeApi({
            cancels: (items) =>
                items.map((c) => ({
                    client_cancel_id: c.client_cancel_id,
                    result: 'refused' as const,
                    reason: 'too_late' as const,
                })),
        });

        const outcome = await flush(api, port);

        expect(outcome.refusedCancellations).toEqual(['s1']);
        expect(queued.size).toBe(0);
        expect(rejected).toMatchObject([
            {
                client_scan_id: 's1',
                ticket_reference: 'AB12-CD34',
                reason_code: 'cancel_too_late',
                seen: false,
            },
        ]);
        expect(outcome.rejectedAfterSync).toEqual(rejected);
        expect(hist.get('s1')?.cancelled).toBeUndefined();
    });

    it('keeps cancellations queued on a network failure and rethrows a 401', async () => {
        const { port, queued } = memoryPort(
            [scan('s1', undefined, { synced: 1 })],
            [],
            [cancel('s1')],
        );

        const outcome = await flush(
            fakeApi({ cancelsThrow: new TypeError('offline') }).api,
            port,
        );
        expect(outcome.failed).toBe(true);
        expect(queued.size).toBe(1);

        await expect(
            flush(
                fakeApi({ cancelsThrow: new DeviceRejectedError('tok') }).api,
                port,
            ),
        ).rejects.toBeInstanceOf(DeviceRejectedError);
    });

    it('batches cancellations at 500', async () => {
        const ids = Array.from(
            { length: 501 },
            (_, i) => `s${String(i).padStart(4, '0')}`,
        );
        const { port, queued } = memoryPort(
            ids.map((id) => scan(id, undefined, { synced: 1 })),
            [],
            ids.map((id, i) =>
                cancel(
                    id,
                    new Date(1_800_000_000_000 + i * 1000).toISOString(),
                ),
            ),
        );
        const { api, submitCancellations } = fakeApi();

        await flush(api, port);

        // Derivation: 501 cancellations, at most 500 per request => 2 requests (500 + 1).
        expect(submitCancellations).toHaveBeenCalledTimes(2);
        expect(submitCancellations.mock.calls[0][0]).toHaveLength(500);
        expect(queued.size).toBe(0);
    });
});

describe('cancellation queue, review fixes', () => {
    it('does not resurrect a scan that an undo dropped while an earlier chunk was in flight', async () => {
        const ids = Array.from(
            { length: 501 },
            (_, i) => `s${String(i).padStart(4, '0')}`,
        );
        const { port, rows } = memoryPort(
            ids.map((id, i) =>
                scan(id, new Date(1_800_000_000_000 + i * 1000).toISOString()),
            ),
        );
        const { api, submitScans } = fakeApi();
        // The first chunk is on the network when the operator undoes the last scan.
        submitScans.mockImplementationOnce(
            async (sent: Array<{ client_scan_id: string }>) => {
                rows.delete('s0500');

                return {
                    results: sent.map((s) => accepted(s.client_scan_id)),
                    accepted: 0,
                    rejected: 0,
                    duplicates: 0,
                };
            },
        );

        await flush(api, port);

        expect(rows.has('s0500')).toBe(false);
        expect(submitScans).toHaveBeenCalledTimes(1);
    });

    it('treats already_cancelled as success: no rejected row, nothing reported, history stays cancelled', async () => {
        const { port, queued, rejected, hist } = memoryPort(
            [scan('s1', undefined, { synced: 1 })],
            [{ ...history('s1'), cancelled: true }],
            [cancel('s1')],
        );
        const { api } = fakeApi({
            cancels: (items) =>
                items.map((c) => ({
                    client_cancel_id: c.client_cancel_id,
                    result: 'refused' as const,
                    reason: 'already_cancelled' as const,
                })),
        });

        const outcome = await flush(api, port);

        expect(outcome.refusedCancellations).toEqual([]);
        expect(outcome.rejectedAfterSync).toEqual([]);
        expect(rejected).toEqual([]);
        expect(queued.size).toBe(0);
        expect(hist.get('s1')?.cancelled).toBe(true);
    });

    it('discards a cancellation whose scan the server rejected in an earlier pass', async () => {
        const { port, queued } = memoryPort([scan('s1')]);
        await flush(
            fakeApi({
                scans: (ids) =>
                    ids.map((id) => rejectedBy(id, 'reentry_not_permitted')),
            }).api,
            port,
        );
        await enqueue({ type: 'cancel', ...cancel('s1') }, port);
        const { api, submitCancellations } = fakeApi();

        await flush(api, port);

        expect(submitCancellations).not.toHaveBeenCalled();
        expect(queued.size).toBe(0);
    });

    it('undoes a search check-in (history token empty) by client_scan_id', async () => {
        const { port, queued } = memoryPort(
            [scan('s1', undefined, { synced: 1, token: '' })],
            [{ ...history('s1'), token: '' }],
        );

        expect(await requestUndo('s1', {}, port)).toBe('queued');
        const { api, submitCancellations } = fakeApi();
        await flush(api, port);

        expect(submitCancellations.mock.calls[0][0]).toMatchObject([
            { client_scan_id: 's1' },
        ]);
        expect(queued.size).toBe(0);
    });

    it('falls back to not_found when a refusal carries no reason', async () => {
        const { port, rejected } = memoryPort(
            [scan('s1', undefined, { synced: 1 })],
            [{ ...history('s1'), cancelled: true }],
            [cancel('s1')],
        );
        const { api } = fakeApi({
            cancels: (items) =>
                items.map((c) => ({
                    client_cancel_id: c.client_cancel_id,
                    result: 'refused' as const,
                    reason: null,
                })),
        });

        await flush(api, port);

        expect(rejected[0].reason_code).toBe('cancel_not_found');
    });
});
