import { dayIdAt, forgetLocalAccept, rememberLocalAccept } from './evaluate';
import { operatorFields } from './nameTag';
import { pendingItems, requestUndo } from './queue';
import type { DoorLists } from './useDoorLists';
import type { DoorSession } from './useDoorSession';
import type { ScanPipeline } from './useScanPipeline';

/** Undo of the last check-in (spec §6.6) and what a refused cancellation puts back. */
export function useDoorUndo(
    session: DoorSession,
    pipeline: ScanPipeline,
    lists: DoorLists,
) {
    function dayOf(scannedAt: string): string | null {
        return dayIdAt(session.days.value, new Date(scannedAt));
    }

    async function onUndo(clientScanId: string): Promise<void> {
        const entry = pipeline.scanHistory.value.find(
            (e) => e.client_scan_id === clientScanId,
        );

        if (entry === undefined) {
            return;
        }

        const gen = session.generation.current();

        await requestUndo(clientScanId, operatorFields(lists.nameTag.value));

        // A wipe meanwhile: nothing of this belongs to the next pairing.
        if (!session.generation.isCurrent(gen)) {
            return;
        }

        forgetLocalAccept(
            session.checkedIn.value,
            entry.admission_id,
            session.reentryPolicy.value,
            dayOf(entry.scanned_at),
        );
        await pipeline.reloadHistory();
        session.pendingCount.value = (await pendingItems()).length;
        void session.guarded(session.requestFlush);
    }

    // A refused cancellation: the server still counts the entry.
    session.onFlushed((outcome) => {
        for (const scanId of outcome.refusedCancellations) {
            const entry = pipeline.scanHistory.value.find(
                (e) => e.client_scan_id === scanId,
            );

            if (entry !== undefined) {
                rememberLocalAccept(
                    session.checkedIn.value,
                    entry.admission_id,
                    session.reentryPolicy.value,
                    dayOf(entry.scanned_at),
                );
            }
        }

        void pipeline.reloadHistory().catch(console.error);
    });

    return { onUndo };
}
