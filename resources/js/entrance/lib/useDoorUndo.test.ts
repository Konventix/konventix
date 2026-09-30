import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { checkedInKey } from './evaluate';
import { createGeneration } from './generation';
import { history, memoryPort } from './queue.testkit';
import type { ScanHistoryEntry } from './store';
import { useDoorUndo } from './useDoorUndo';
import type { UndoPipeline, UndoSession } from './useDoorUndo';

// Local noon, so the device-clock day is 2026-09-30 in any timezone.
const SCANNED_AT = new Date(2026, 8, 30, 12, 0, 0).toISOString();
const DAY = { day_id: 'day-1', date: '2026-09-30' };

function setup(policy: 'once_per_day' | 'once_only', entry: ScanHistoryEntry) {
    const kit = memoryPort([], [entry]);
    const checkedIn = ref(new Set<string>());
    const pendingCount = ref(0);
    const hooks: Array<(o: never) => void> = [];
    const guarded = vi.fn(async () => undefined);
    const session = {
        days: ref([DAY]),
        checkedIn,
        reentryPolicy: ref(policy),
        pendingCount,
        generation: createGeneration(),
        guarded,
        requestFlush: vi.fn(),
        onFlushed: (fn: (o: never) => void) => void hooks.push(fn),
    } as unknown as UndoSession;
    const pipeline = {
        scanHistory: ref([entry]),
        reloadHistory: vi.fn(async () => undefined),
    } as unknown as UndoPipeline;
    const undo = useDoorUndo(
        session,
        pipeline,
        { nameTag: ref({ user_id: 'u1', label: 'Anna' }) } as never,
        kit.port,
    );

    return { kit, checkedIn, pendingCount, pipeline, guarded, undo };
}

const entry = (): ScanHistoryEntry => ({
    ...history('s1'),
    synced: true,
    scanned_at: SCANNED_AT,
});

describe('useDoorUndo', () => {
    it.each([
        ['once_per_day', `adm-s1:day-1`],
        ['once_only', 'adm-s1'],
    ] as const)(
        'forgets the %s key and queues the cancel',
        async (policy, key) => {
            const t = setup(policy, entry());

            // Derivation: the accept remembered checkedInKey(adm, policy, dayIdAt(scan)).
            expect(checkedInKey('adm-s1', policy, 'day-1')).toBe(key);
            t.checkedIn.value.add(key);
            t.checkedIn.value.add('other');

            expect(await t.undo.onUndo('s1')).toBe(true);

            expect([...t.checkedIn.value]).toEqual(['other']);
            expect([...t.kit.queued.values()]).toHaveLength(1);
            expect([...t.kit.queued.values()][0]).toMatchObject({
                client_scan_id: 's1',
                operator_user_id: 'u1',
            });
            expect(t.pendingCount.value).toBe(1);
            expect(t.pipeline.reloadHistory).toHaveBeenCalled();
            expect(t.guarded).toHaveBeenCalled();
        },
    );

    it('answers false for an unknown scan and when the store fails', async () => {
        const t = setup('once_only', entry());
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});

        expect(await t.undo.onUndo('nope')).toBe(false);

        t.kit.port.getScan = async () => {
            throw new Error('idb');
        };
        t.checkedIn.value.add('adm-s1');

        expect(await t.undo.onUndo('s1')).toBe(false);
        expect(t.checkedIn.value.has('adm-s1')).toBe(true);
        expect(error).toHaveBeenCalled();
        error.mockRestore();
    });

    it('puts the key back for a refused cancellation only', async () => {
        const t = setup('once_per_day', entry());

        await t.undo.settleRefused({ refusedCancellations: ['s1', 'ghost'] });

        expect([...t.checkedIn.value]).toEqual(['adm-s1:day-1']);

        const untouched = setup('once_per_day', entry());

        await untouched.undo.settleRefused({ refusedCancellations: [] });

        expect(untouched.checkedIn.value.size).toBe(0);
    });
});
