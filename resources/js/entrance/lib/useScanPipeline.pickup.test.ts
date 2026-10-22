import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import * as feedback from './feedback';
import { createGeneration } from './generation';
import * as queue from './queue';
import * as store from './store';
import type { DeviceContext } from './sync';
import type { DoorLists } from './useDoorLists';
import { useDoorPickup } from './useDoorPickup';
import type { DoorSession } from './useDoorSession';
import { useScanPipeline } from './useScanPipeline';

vi.mock('./queue', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    enqueue: vi.fn(),
    pendingItems: vi.fn(),
    releaseOrphanedAwaiting: vi.fn(),
    dropUnsyncedScan: vi.fn(),
}));
vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    allHistory: vi.fn(),
    allRejected: vi.fn(),
    putHistory: vi.fn(),
    resolveConditions: vi.fn(),
    markAllRejectedSeen: vi.fn(),
}));
vi.mock('./feedback', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    playFeedback: vi.fn(),
}));

/**
 * ADR-0087 point 6: a pickup QR (`KVXP1.`) is not a ticket. The scan pipeline
 * routes it before any evaluation: at a pickup point it opens the pickup
 * sheet, anywhere else it answers red — and in neither case does anything
 * reach the scan queue or the history, so no code and nothing of an order is
 * stored on the device.
 */
function setup(handsOverPickups: boolean | undefined) {
    const resets: Array<() => void> = [];
    const context = ref<DeviceContext>({
        event: { id: 'e1', name: 'SX31', timezone: 'Europe/Berlin' },
        checkpoint: {
            id: 'c1',
            name: 'Infopoint',
            ...(handsOverPickups === undefined
                ? {}
                : { hands_over_pickups: handsOverPickups }),
        },
        device: { label: 'Tablet 1', expires_at: null },
    });
    const session = {
        generation: createGeneration(),
        context,
        onReset: (fn: () => void) => resets.push(fn),
        onHydrate: vi.fn(),
        onFlushed: vi.fn(),
        localState: () => ({
            keys: [],
            revoked: new Set<string>(),
            checkedIn: new Set<string>(),
            days: [],
            reentryPolicy: 'unlimited',
        }),
        conditionsByAdmission: ref(new Map()),
        checkedIn: ref(new Set<string>()),
        reentryPolicy: ref('unlimited'),
        pendingCount: ref(0),
        guarded: vi.fn(),
        requestFlush: vi.fn(),
    } as unknown as DoorSession;
    const lists = {
        nameTag: ref({ user_id: null, label: 'Kai' }),
        nameTagOpen: ref(false),
        eventChecks: ref([]),
        feedEntered: ref(new Set<string>()),
    } as unknown as DoorLists;
    const camera = { resume: vi.fn() };
    const pipeline = useScanPipeline(session, camera, lists);

    return {
        pipeline,
        camera,
        resets,
        pickup: useDoorPickup(pipeline, lists),
    };
}

beforeEach(() => {
    vi.resetAllMocks();
    vi.mocked(queue.enqueue).mockResolvedValue(undefined as never);
    vi.mocked(queue.pendingItems).mockResolvedValue([]);
    vi.mocked(store.allHistory).mockResolvedValue([]);
    vi.mocked(store.putHistory).mockResolvedValue('k');
});

describe('a pickup QR in the scan pipeline', () => {
    it('opens the pickup sheet at a pickup point and stores nothing', async () => {
        const { pipeline } = setup(true);

        await pipeline.onCode('  KVXP1.ABCD-EFGH ');

        expect(pipeline.pickupOpen.value).toBe(true);
        expect(pipeline.pickupScan.value).toEqual({
            code: 'KVXP1.ABCD-EFGH',
            seq: 1,
        });
        expect(pipeline.verdict.value).toBeNull();
        expect(queue.enqueue).not.toHaveBeenCalled();
        expect(store.putHistory).not.toHaveBeenCalled();
    });

    it('answers red anywhere else, never as a ticket scan, and stores nothing', async () => {
        for (const flag of [false, undefined]) {
            const { pipeline } = setup(flag);

            await pipeline.onCode('KVXP1.ABCD-EFGH');

            expect(pipeline.pickupOpen.value).toBe(false);
            expect(pipeline.verdict.value).toMatchObject({
                kind: 'red',
                word: 'PICKUP CODE',
                reference: null,
            });
            expect(feedback.playFeedback).toHaveBeenCalledWith('refuse', true);
        }

        expect(queue.enqueue).not.toHaveBeenCalled();
        expect(store.putHistory).not.toHaveBeenCalled();
    });

    it('feeds further pickup QRs to the open sheet and ignores tickets meanwhile', async () => {
        const { pipeline, camera } = setup(true);

        await pipeline.onCode('KVXP1.ABCD-EFGH');
        await pipeline.onCode('KVX1.some.ticket');
        await pipeline.onCode('KVXP1.ABCD-EFGH');

        expect(pipeline.pickupScan.value).toEqual({
            code: 'KVXP1.ABCD-EFGH',
            seq: 2,
        });
        expect(queue.enqueue).not.toHaveBeenCalled();
        // Every ignored or handed-on code gives the camera back.
        expect(camera.resume).toHaveBeenCalled();
    });

    it('still buffers a ticket like any scan when no sheet is up', async () => {
        const { pipeline } = setup(true);

        await pipeline.onCode('KVX1.not-a-valid-token');

        expect(pipeline.pickupOpen.value).toBe(false);
        expect(queue.enqueue).toHaveBeenCalledOnce();
    });

    it('opens the sheet by hand only at a pickup point, and a reset closes it', () => {
        const elsewhere = setup(false);

        elsewhere.pickup.openPickup();

        expect(elsewhere.pipeline.pickupOpen.value).toBe(false);

        const here = setup(true);

        here.pickup.openPickup();

        expect(here.pipeline.pickupOpen.value).toBe(true);
        expect(here.pipeline.overlayOpen.value).toBe(true);

        here.resets.forEach((reset) => reset());

        expect(here.pipeline.pickupOpen.value).toBe(false);
        expect(here.pipeline.pickupScan.value).toBeNull();
    });
});
