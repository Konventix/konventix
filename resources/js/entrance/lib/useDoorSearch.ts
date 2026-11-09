import { computed, ref } from 'vue';
import { checkedInKey, dayIdAt } from './evaluate';
import { playFeedback } from './feedback';
import { handoutWords, resolveHandout } from './handout';
import { operatorFields } from './nameTag';
import { verdictInput } from './search';
import { allHistory, getHistory, putHistory } from './store';
import type { ScanHistoryEntry } from './store';
import type { DoorLists } from './useDoorLists';
import type { DoorSession } from './useDoorSession';
import type { ScanPipeline } from './useScanPipeline';
import { buildVerdict } from './verdict';

/**
 * Door search (spec §6.5): the state of the sheet and what its two outcomes do
 * to the door. Names never pass through here: the sheet keeps them in its own
 * refs, and all this hands on is the server's verdict (ids and a type label).
 */
export function useDoorSearch(
    session: DoorSession,
    pipeline: ScanPipeline,
    lists: DoorLists,
) {
    /** Read when the sheet opens and dropped when it closes; never a long-lived copy. */
    const searchHistory = ref<ScanHistoryEntry[]>([]);
    const operatorTag = computed(() => operatorFields(lists.nameTag.value));

    // `searchOpen` itself is reset by the pipeline's `resetTransient`.
    session.onReset(() => {
        searchHistory.value = [];
    });

    async function openSearch(): Promise<void> {
        const gen = session.generation.current();
        const history = await allHistory().catch((error) => {
            // Without history only the offline reference search is empty.
            console.error(error);

            return [];
        });

        if (!session.generation.isCurrent(gen)) {
            return;
        }

        searchHistory.value = history;
        // Set before the sheet mounts and takes focus, so the wedge input does
        // not pull it back.
        pipeline.searchOpen.value = true;
    }

    function closeSearch(): void {
        pipeline.searchOpen.value = false;
        searchHistory.value = [];
    }

    /**
     * Offline hit: the stored token goes through exactly the path a scan takes,
     * with the direction the operator chose. The sheet is closed first: `onCode`
     * ignores codes while it is open.
     */
    async function onOfflineScan(
        token: string,
        direction: 'in' | 'out',
    ): Promise<void> {
        closeSearch();
        pipeline.scanDirection.value = direction;
        await pipeline.onCode(token);
    }

    /**
     * The server checked a guest in or out by name. Show it as any verdict and
     * keep the device consistent with what the server now knows: an accepted IN
     * is in the lane's duplicate set, and history has an entry (no token, there
     * was no code; already synced) that Slice 5's undo finds by client_scan_id.
     * `scannedAt` is the attempt's sent time: history and day key use that instant.
     */
    async function onSearchVerdict(
        served: Konventix.Admission.Data.EntranceVerdictData,
        scannedAt: Date,
    ): Promise<void> {
        const gen = session.generation.current();

        // A yellow verdict left open behind this guest is released first, as scan() does.
        await pipeline.releasePendingScan();

        // A wipe meanwhile: the screen and the store belong to the next pairing.
        if (!session.generation.isCurrent(gen)) {
            return;
        }

        const input = verdictInput(served);
        // The instant the check-in was sent (and the server stored), not the answer's.
        const at = scannedAt;

        // A check-in by name knows the ticket type's name; the crew list covers crew (#759).
        pipeline.verdict.value = buildVerdict({
            ...input,
            handout: handoutWords(
                resolveHandout(session.badgeHandouts.value, {
                    crew:
                        input.decision.admissionId !== null &&
                        session.crewAdmissions.value.has(
                            input.decision.admissionId,
                        ),
                    typeName: input.ticketType,
                }),
            ),
        });
        playFeedback(
            input.decision.accepted ? 'accept' : 'refuse',
            pipeline.soundOn.value,
        );

        if (input.decision.accepted && input.direction === 'in') {
            // The day comes from the device clock through the same helper the
            // undo uses (Task 5.7), not from the server's answer.
            session.checkedIn.value.add(
                checkedInKey(
                    input.decision.admissionId,
                    session.reentryPolicy.value,
                    dayIdAt(session.days.value, at),
                ),
            );
        }

        try {
            // A replayed answer after a lost first response is the first time
            // this device sees the verdict, so `duplicate` says nothing about
            // whether a row exists: keep an existing row, write it otherwise.
            if ((await getHistory(served.clientScanId)) !== undefined) {
                return;
            }

            // A wipe meanwhile: the store belongs to the next pairing.
            if (!session.generation.isCurrent(gen)) {
                return;
            }

            await putHistory({
                client_scan_id: served.clientScanId,
                admission_id: served.admissionId,
                ticket_reference: served.ticketReference,
                token: '',
                direction: served.direction,
                scanned_at: at.toISOString(),
                accepted: input.decision.accepted,
                synced: true,
            });
            await pipeline.reloadHistory();
        } catch (error) {
            // History only feeds search and undo; the check-in itself is on the server.
            console.error(error);
        }
    }

    return {
        searchHistory,
        operatorTag,
        openSearch,
        closeSearch,
        onOfflineScan,
        onSearchVerdict,
    };
}

export type DoorSearch = ReturnType<typeof useDoorSearch>;
