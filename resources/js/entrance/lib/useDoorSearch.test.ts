import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import * as feedback from './feedback';
import { createGeneration } from './generation';
import * as store from './store';
import type { DoorLists } from './useDoorLists';
import { useDoorSearch } from './useDoorSearch';
import type { DoorSession } from './useDoorSession';
import type { ScanPipeline } from './useScanPipeline';

vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    allHistory: vi.fn(),
    getHistory: vi.fn(),
    putHistory: vi.fn(),
}));
vi.mock('./feedback', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    playFeedback: vi.fn(),
}));

// The device clock in these tests: 2026-08-12 10:00 local, the event's day d1.
const DAYS = [{ day_id: 'd1', date: '2026-08-12', sequence: 1, label: null }];

function served(
    over: Partial<Konventix.Admission.Data.EntranceVerdictData> = {},
): Konventix.Admission.Data.EntranceVerdictData {
    return {
        clientScanId: 'scan-1',
        result: 'accepted',
        reasonCode: null,
        direction: 'in',
        admissionId: '01HZZZZZZZZZZZZZZZZZAB12CD34',
        ticketReference: 'CD34-AB12',
        typeLabel: 'Weekend',
        // The server's day differs from the device's on purpose: the device clock decides.
        dayId: 'server-day',
        duplicate: false,
        ...over,
    };
}

function setup() {
    const generation = createGeneration();
    const resets: Array<() => void> = [];
    const session = {
        generation,
        days: ref(DAYS),
        reentryPolicy: ref<'once_per_day'>('once_per_day'),
        checkedIn: ref(new Set<string>()),
        crewAdmissions: ref(new Set<string>()),
        badgeHandouts: ref(null),
        onReset: (fn: () => void) => resets.push(fn),
    } as unknown as DoorSession;
    const pipeline = {
        searchOpen: ref(false),
        scanDirection: ref<'in' | 'out'>('in'),
        verdict: ref(null),
        soundOn: ref(true),
        onCode: vi.fn().mockResolvedValue(undefined),
        releasePendingScan: vi.fn().mockResolvedValue(undefined),
        // A recorded check-in reloads the history ref (#563: missing, it
        // threw into the console on every accepted search verdict).
        reloadHistory: vi.fn().mockResolvedValue(undefined),
    } as unknown as ScanPipeline;
    const lists = {
        nameTag: ref({ user_id: 'u1', label: 'Kim' }),
    } as unknown as DoorLists;

    return {
        session,
        pipeline,
        resets,
        generation,
        search: useDoorSearch(session, pipeline, lists),
    };
}

beforeEach(() => {
    vi.resetAllMocks();
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-08-12T10:00:00'));
    vi.mocked(store.putHistory).mockResolvedValue('k');
    vi.mocked(store.allHistory).mockResolvedValue([]);
    vi.mocked(store.getHistory).mockResolvedValue(undefined);
});

describe('useDoorSearch', () => {
    it('shows an accepted check-in by name as a verdict, remembers it for the day and records a token-less history row', async () => {
        const { search, pipeline, session } = setup();

        await search.onSearchVerdict(served(), new Date());

        expect(pipeline.verdict.value).toMatchObject({
            kind: 'green',
            direction: 'in',
            ticketType: 'Weekend',
            clientScanId: 'scan-1',
        });
        expect(feedback.playFeedback).toHaveBeenCalledWith('accept', true);
        // once_per_day key from the DEVICE clock's day (d1), not the server's dayId.
        expect([...session.checkedIn.value]).toEqual([
            '01HZZZZZZZZZZZZZZZZZAB12CD34:d1',
        ]);
        expect(store.putHistory).toHaveBeenCalledWith({
            client_scan_id: 'scan-1',
            admission_id: '01HZZZZZZZZZZZZZZZZZAB12CD34',
            ticket_reference: 'CD34-AB12',
            token: '',
            direction: 'in',
            scanned_at: new Date('2026-08-12T10:00:00').toISOString(),
            accepted: true,
            synced: true,
        });
        expect(pipeline.reloadHistory).toHaveBeenCalledOnce();
    });

    it('stamps the history row and the day key with the sent time, not the answer time', async () => {
        const { search, session } = setup();
        const sent = new Date('2026-08-12T09:58:00');

        // The answer arrives two minutes later.
        await search.onSearchVerdict(served(), sent);

        expect(store.putHistory).toHaveBeenCalledWith(
            expect.objectContaining({ scanned_at: sent.toISOString() }),
        );
        expect([...session.checkedIn.value]).toEqual([
            '01HZZZZZZZZZZZZZZZZZAB12CD34:d1',
        ]);
    });

    it('does not remember a refusal or a check-out as checked in', async () => {
        const { search, session } = setup();

        await search.onSearchVerdict(
            served({ result: 'rejected', reasonCode: 'reentry_not_permitted' }),
            new Date(),
        );
        await search.onSearchVerdict(served({ direction: 'out' }), new Date());

        expect(session.checkedIn.value.size).toBe(0);
        expect(feedback.playFeedback).toHaveBeenCalledWith('refuse', true);
    });

    it('writes the row for a replayed answer when the first response was lost, and only once', async () => {
        const { search } = setup();
        const rows = new Map<string, unknown>();
        vi.mocked(store.getHistory).mockImplementation(
            async (id: string) => rows.get(id) as never,
        );
        vi.mocked(store.putHistory).mockImplementation(async (row) => {
            rows.set(row.client_scan_id, row);

            return 'k';
        });

        // The first response never arrived; the retry is the first time the device sees the verdict.
        await search.onSearchVerdict(served({ duplicate: true }), new Date());
        // A further replay finds the row and leaves it alone.
        await search.onSearchVerdict(served({ duplicate: true }), new Date());

        expect(store.putHistory).toHaveBeenCalledTimes(1);
        expect(rows.get('scan-1')).toMatchObject({
            token: '',
            synced: true,
            direction: 'in',
        });
    });

    it('keeps the row of a first answer when the same id is answered again', async () => {
        const { search } = setup();
        vi.mocked(store.getHistory).mockResolvedValue({
            client_scan_id: 'scan-1',
        } as never);

        await search.onSearchVerdict(served({ duplicate: true }), new Date());

        expect(store.putHistory).not.toHaveBeenCalled();
    });

    it('writes nothing to the store when the device was wiped meanwhile', async () => {
        const { search, pipeline, generation } = setup();
        vi.mocked(pipeline.releasePendingScan).mockImplementation(async () => {
            generation.bump();
        });

        await search.onSearchVerdict(served(), new Date());

        expect(store.putHistory).not.toHaveBeenCalled();
    });

    it('reads the history when the sheet opens, drops it when it closes and when the device is reset', async () => {
        const { search, pipeline, resets } = setup();
        vi.mocked(store.allHistory).mockResolvedValue([
            { client_scan_id: 'h1' } as never,
        ]);

        await search.openSearch();

        expect(pipeline.searchOpen.value).toBe(true);
        expect(search.searchHistory.value).toHaveLength(1);

        search.closeSearch();

        expect(pipeline.searchOpen.value).toBe(false);
        expect(search.searchHistory.value).toEqual([]);

        await search.openSearch();
        resets.forEach((fn) => fn());

        expect(search.searchHistory.value).toEqual([]);
    });

    it('closes the sheet before running an offline hit through the scan path, which ignores codes while it is open', async () => {
        const { search, pipeline } = setup();
        pipeline.searchOpen.value = true;
        let openDuringScan: boolean | null = null;
        vi.mocked(pipeline.onCode).mockImplementation(async () => {
            openDuringScan = pipeline.searchOpen.value;
        });

        await search.onOfflineScan('tok', 'out');

        expect(pipeline.scanDirection.value).toBe('out');
        expect(pipeline.onCode).toHaveBeenCalledWith('tok');
        expect(openDuringScan).toBe(false);
    });

    it('hands the sheet the name tag as operator fields', () => {
        const { search } = setup();

        expect(search.operatorTag.value).toEqual({ operator_user_id: 'u1' });
    });
});

describe('useDoorSearch handout (#759)', () => {
    it('shows what to hand over for the ticket type the server named, and nothing without a table', async () => {
        const { search, pipeline, session } = setup();
        const at = new Date('2026-08-12T10:00:00');
        const handout = () =>
            (pipeline.verdict.value as unknown as { handout: string | null })
                .handout;

        await search.onSearchVerdict(served(), at);
        expect(handout()).toBeNull();

        session.badgeHandouts.value = {
            types: [
                { id: 't1', name: 'Weekend', label: true, a6: 'printer' },
                { id: 't2', name: 'Day pass', label: false, a6: 'none' },
            ],
            crew: { label: true, a6: 'none' },
            default: { label: true, a6: 'none' },
        };
        await search.onSearchVerdict(served(), at);

        expect(handout()).toBe('A6 from the printer + label');
    });
});
