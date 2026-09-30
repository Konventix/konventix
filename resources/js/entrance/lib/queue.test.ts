// resources/js/entrance/lib/queue.test.ts
import { describe, expect, it, vi } from 'vitest';
import {
    BATCH_SIZE,
    dropUnsyncedScan,
    enqueue,
    flush,
    releaseOrphanedAwaiting,
} from './queue';
import {
    accepted,
    apiAnswering,
    history,
    memoryPort,
    rejectedBy,
    scan,
} from './queue.testkit';
import { DeviceRejectedError } from './sync';

describe('flush ordering', () => {
    it('uploads oldest first regardless of insertion order', async () => {
        const { port } = memoryPort([
            scan('c', '2026-09-30T10:00:03Z'),
            scan('a', '2026-09-30T10:00:01Z'),
            scan('b', '2026-09-30T10:00:02Z'),
        ]);
        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));

        await flush(api, port);

        expect(
            submitScans.mock.calls[0][0].map(
                (s: { client_scan_id: string }) => s.client_scan_id,
            ),
        ).toEqual(['a', 'b', 'c']);
    });

    it('chunks by 500 and loses nothing (the old submitScans dropped the tail)', async () => {
        const many = Array.from({ length: BATCH_SIZE + 1 }, (_, i) =>
            scan(
                `s${String(i).padStart(4, '0')}`,
                new Date(1_800_000_000_000 + i * 1000).toISOString(),
            ),
        );
        const { port, rows } = memoryPort(many);
        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));

        const outcome = await flush(api, port);

        expect(submitScans).toHaveBeenCalledTimes(2);
        expect(submitScans.mock.calls[0][0]).toHaveLength(500);
        expect(submitScans.mock.calls[1][0]).toHaveLength(1);
        expect(outcome.sent).toBe(501);
        expect([...rows.values()].every((r) => r.synced === 1)).toBe(true);
    });

    it('holds back a scan that still awaits its document-check answer', async () => {
        const { port, rows } = memoryPort([
            scan('held', '2026-09-30T10:00:00Z', { awaiting_conditions: 1 }),
            scan('ready', '2026-09-30T10:00:01Z'),
        ]);
        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));

        await flush(api, port);

        expect(
            submitScans.mock.calls[0][0].map(
                (s: { client_scan_id: string }) => s.client_scan_id,
            ),
        ).toEqual(['ready']);
        expect(rows.get('held')?.synced).toBe(0);
    });
});

describe('flush per-result handling (spec 5.3)', () => {
    it('accepted results become synced, in the queue and in the history', async () => {
        const { port, rows, hist, rejected } = memoryPort(
            [scan('a', '2026-09-30T10:00:00Z')],
            [history('a', 'AB12-CD34')],
        );
        const { api } = apiAnswering((ids) => ids.map(accepted));

        const outcome = await flush(api, port);

        expect(rows.get('a')?.synced).toBe(1);
        expect(hist.get('a')?.synced).toBe(true);
        expect(rejected).toEqual([]);
        expect(outcome.rejectedAfterSync).toEqual([]);
    });

    it('a scan the door admitted and the server refused lands in the rejected list with reference and reason', async () => {
        const { port, rows, rejected } = memoryPort(
            [scan('a', '2026-09-30T10:00:00Z')],
            [history('a', 'AB12-CD34')],
        );
        const { api } = apiAnswering((ids) =>
            ids.map((id) => rejectedBy(id, 'admission_not_valid')),
        );

        const outcome = await flush(api, port);

        expect(rejected).toHaveLength(1);
        expect(rejected[0]).toMatchObject({
            client_scan_id: 'a',
            ticket_reference: 'AB12-CD34',
            reason_code: 'admission_not_valid',
            seen: false,
        });
        expect(outcome.rejectedAfterSync).toEqual(rejected);
        expect(rows.get('a')?.synced).toBe(1); // reported, not retried forever
    });

    it('a scan the door already refused is synced but not listed again', async () => {
        const { port, rejected } = memoryPort([
            scan('a', '2026-09-30T10:00:00Z', {
                local_result: 'rejected',
                local_reason: 'invalid_signature',
            }),
        ]);
        const { api } = apiAnswering((ids) =>
            ids.map((id) => rejectedBy(id, 'invalid_signature')),
        );

        await flush(api, port);

        expect(rejected).toEqual([]);
    });

    it('a rejected scan with no history row (forged token) is listed without a reference', async () => {
        const { port, rejected } = memoryPort([
            scan('a', '2026-09-30T10:00:00Z'),
        ]);
        const { api } = apiAnswering((ids) =>
            ids.map((id) => rejectedBy(id, 'unknown_admission')),
        );

        await flush(api, port);

        expect(rejected[0].ticket_reference).toBeNull();
    });

    it('a duplicate answer is handled like the original result', async () => {
        const { port, rows } = memoryPort([scan('a', '2026-09-30T10:00:00Z')]);
        const { api } = apiAnswering((ids) =>
            ids.map((id) => ({ ...accepted(id), duplicate: true })),
        );

        await flush(api, port);

        expect(rows.get('a')?.synced).toBe(1);
    });

    it('a scan the server did not answer stays queued', async () => {
        const { port, rows } = memoryPort([
            scan('a', '2026-09-30T10:00:00Z'),
            scan('b', '2026-09-30T10:00:01Z'),
        ]);
        const { api } = apiAnswering((ids) => [accepted(ids[0])]);

        await flush(api, port);

        expect(rows.get('a')?.synced).toBe(1);
        expect(rows.get('b')?.synced).toBe(0);
    });
});

describe('flush answer edge cases', () => {
    it('ignores an answer for an id that was not sent', async () => {
        const { port, rows, rejected } = memoryPort([
            scan('a', '2026-09-30T10:00:00Z'),
        ]);
        const { api } = apiAnswering((ids) => [
            accepted(ids[0]),
            rejectedBy('ghost', 'invalid_signature'),
        ]);

        const outcome = await flush(api, port);

        expect(outcome.sent).toBe(1);
        expect(rows.has('ghost')).toBe(false);
        expect(rejected).toHaveLength(0);
    });

    it('counts a duplicated answer id once', async () => {
        const { port, rows } = memoryPort([scan('a', '2026-09-30T10:00:00Z')]);
        const { api } = apiAnswering((ids) => [
            accepted(ids[0]),
            accepted(ids[0]),
        ]);

        const outcome = await flush(api, port);

        expect(outcome.sent).toBe(1);
        expect(rows.get('a')?.synced).toBe(1);
    });

    it('breaks a timestamp tie by client_scan_id', async () => {
        const { port } = memoryPort([
            scan('b', '2026-09-30T10:00:00Z'),
            scan('a', '2026-09-30T10:00:00Z'),
        ]);
        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));

        await flush(api, port);

        expect(
            submitScans.mock.calls[0][0].map(
                (s: { client_scan_id: string }) => s.client_scan_id,
            ),
        ).toEqual(['a', 'b']);
    });
});

describe('flush failures', () => {
    it('a network error leaves everything queued and reports failed', async () => {
        const { port, rows } = memoryPort([scan('a', '2026-09-30T10:00:00Z')]);
        const api = {
            submitScans: vi.fn(async () => {
                throw new TypeError('offline');
            }),
        } as never;

        const outcome = await flush(api, port);

        expect(outcome.failed).toBe(true);
        expect(rows.get('a')?.synced).toBe(0);
    });

    it('stops at the first failing chunk and keeps the later chunks queued', async () => {
        const many = Array.from({ length: BATCH_SIZE + 1 }, (_, i) =>
            scan(
                `s${String(i).padStart(4, '0')}`,
                new Date(1_800_000_000_000 + i * 1000).toISOString(),
            ),
        );
        const { port, rows } = memoryPort(many);
        let call = 0;
        const api = {
            submitScans: vi.fn(
                async (sent: Array<{ client_scan_id: string }>) => {
                    if (call++ === 1) {
                        throw new TypeError('offline');
                    }

                    return {
                        results: sent.map((s) => accepted(s.client_scan_id)),
                        accepted: 0,
                        rejected: 0,
                        duplicates: 0,
                    };
                },
            ),
        } as never;

        const outcome = await flush(api, port);

        expect(outcome).toMatchObject({ sent: 500, failed: true });
        expect(rows.get('s0000')?.synced).toBe(1);
        expect(rows.get('s0499')?.synced).toBe(1);
        expect(rows.get('s0500')?.synced).toBe(0);
    });

    it('rethrows DeviceRejectedError so the app can wipe (401 is not "offline")', async () => {
        const { port } = memoryPort([scan('a', '2026-09-30T10:00:00Z')]);
        const api = {
            submitScans: vi.fn(async () => {
                throw new DeviceRejectedError('tok');
            }),
        } as never;

        await expect(flush(api, port)).rejects.toBeInstanceOf(
            DeviceRejectedError,
        );
    });
});

describe('dropUnsyncedScan and enqueue', () => {
    it('drops a scan that never left the device, with its history row', async () => {
        const { port, rows, hist } = memoryPort(
            [scan('a', '2026-09-30T10:00:00Z')],
            [history('a', 'AB12-CD34')],
        );

        expect(await dropUnsyncedScan('a', port)).toBe(true);
        expect(rows.has('a')).toBe(false);
        expect(hist.has('a')).toBe(false);
    });

    it('refuses to drop a synced scan (that needs a cancellation, slice 5) or an unknown one', async () => {
        const { port, rows } = memoryPort([
            scan('a', '2026-09-30T10:00:00Z', { synced: 1 }),
        ]);

        expect(await dropUnsyncedScan('a', port)).toBe(false);
        expect(await dropUnsyncedScan('nope', port)).toBe(false);
        expect(rows.has('a')).toBe(true);
    });

    it('enqueue stores a scan and rejects a cancellation until slice 5', async () => {
        const { port, rows } = memoryPort([]);

        await enqueue(
            {
                type: 'scan',
                token: 't',
                client_scan_id: 'x',
                scanned_at: '2026-09-30T10:00:00Z',
                direction: 'in',
                conditions_checked: [],
            },
            port,
        );
        expect(rows.get('x')).toMatchObject({
            client_scan_id: 'x',
            synced: 0,
            awaiting_conditions: 0,
            local_result: 'accepted',
        });

        await expect(
            enqueue(
                {
                    type: 'cancel',
                    client_cancel_id: 'c',
                    client_scan_id: 'x',
                    requested_at: '2026-09-30T10:01:00Z',
                },
                port,
            ),
        ).rejects.toThrow(/slice 5/);
    });
});

describe('releaseOrphanedAwaiting', () => {
    it('turns a stranded awaiting row into an uploadable scan with no answers recorded', async () => {
        const { port, rows } = memoryPort([
            scan('held', '2026-09-30T10:00:00Z', { awaiting_conditions: 1 }),
            scan('done', '2026-09-30T10:00:01Z', {
                awaiting_conditions: 0,
                conditions_checked: [{ key: 'id', outcome: 'confirmed' }],
            }),
            scan('sent', '2026-09-30T10:00:02Z', {
                awaiting_conditions: 1,
                synced: 1,
            }),
        ]);

        expect(await releaseOrphanedAwaiting(port)).toBe(1);
        expect(rows.get('held')).toMatchObject({
            awaiting_conditions: 0,
            conditions_checked: [],
            synced: 0,
        });
        expect(rows.get('done')?.conditions_checked).toHaveLength(1);
        expect(rows.get('sent')?.awaiting_conditions).toBe(1);

        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));
        await flush(api, port);
        expect(
            submitScans.mock.calls[0][0].map(
                (s: { client_scan_id: string }) => s.client_scan_id,
            ),
        ).toEqual(['held', 'done']);
    });
});

describe('operator name tag', () => {
    it('uploads the operator stored with the scan, and only the field that is set', async () => {
        const { port } = memoryPort([
            scan('crew', '2026-09-30T10:00:01Z', {
                operator_user_id: '01j0000000000000000000kim1',
                operator_label: null,
            }),
            scan('typed', '2026-09-30T10:00:02Z', {
                operator_user_id: null,
                operator_label: 'Kim from the bar',
            }),
            scan('none', '2026-09-30T10:00:03Z'),
        ]);
        const { api, submitScans } = apiAnswering((ids) => ids.map(accepted));

        await flush(api, port);

        const sent = submitScans.mock.calls[0][0] as Array<
            Record<string, unknown>
        >;
        expect(sent[0]).toMatchObject({
            client_scan_id: 'crew',
            operator_user_id: '01j0000000000000000000kim1',
        });
        expect(sent[0]).not.toHaveProperty('operator_label');
        expect(sent[1]).toMatchObject({
            client_scan_id: 'typed',
            operator_label: 'Kim from the bar',
        });
        expect(sent[1]).not.toHaveProperty('operator_user_id');
        expect(sent[2]).not.toHaveProperty('operator_user_id');
        expect(sent[2]).not.toHaveProperty('operator_label');
    });

    it('enqueue keeps the operator on the buffered row, and only the field that is set', async () => {
        const { port, rows } = memoryPort([]);

        await enqueue(
            {
                type: 'scan',
                client_scan_id: 's1',
                token: 't',
                scanned_at: '2026-09-30T10:00:00Z',
                direction: 'in',
                conditions_checked: [],
                operator_user_id: '01j0000000000000000000kim1',
            },
            port,
        );

        expect(rows.get('s1')).toMatchObject({
            operator_user_id: '01j0000000000000000000kim1',
        });
        expect(rows.get('s1')).not.toHaveProperty('operator_label');
    });
});

describe('operator label cap', () => {
    it('trims and caps the label to 60 characters before it is stored, and drops a blank one', async () => {
        const { port, rows } = memoryPort([]);
        const base = {
            type: 'scan' as const,
            token: 't',
            scanned_at: '2026-09-30T10:00:00Z',
            direction: 'in' as const,
            conditions_checked: [],
        };

        await enqueue(
            {
                ...base,
                client_scan_id: 'long',
                operator_label: `  ${'x'.repeat(80)}  `,
            },
            port,
        );
        await enqueue(
            { ...base, client_scan_id: 'blank', operator_label: '   ' },
            port,
        );

        expect(rows.get('long')?.operator_label).toBe('x'.repeat(60));
        expect(rows.get('blank')).not.toHaveProperty('operator_label');
    });

    it('caps by code points, never leaving half an emoji', async () => {
        const { port, rows } = memoryPort([]);
        const base = {
            type: 'scan' as const,
            token: 't',
            scanned_at: '2026-09-30T10:00:00Z',
            direction: 'in' as const,
            conditions_checked: [],
        };

        await enqueue(
            {
                ...base,
                client_scan_id: 'emoji',
                operator_label: `${'x'.repeat(59)}😀😀`,
            },
            port,
        );
        await enqueue(
            { ...base, client_scan_id: 'uml', operator_label: 'ä'.repeat(70) },
            port,
        );

        const emoji = rows.get('emoji')?.operator_label as string;
        expect(Array.from(emoji)).toHaveLength(60);
        expect(emoji.endsWith('😀')).toBe(true);
        expect(JSON.parse(JSON.stringify(emoji))).toBe(emoji);
        expect(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])/.test(emoji)).toBe(false);
        expect(rows.get('uml')?.operator_label).toBe('ä'.repeat(60));
    });
});
