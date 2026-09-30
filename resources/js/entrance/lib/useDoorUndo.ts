import { dayIdAt, forgetLocalAccept, rememberLocalAccept } from './evaluate';
import { operatorFields } from './nameTag';
import { idbPort, pendingItems, requestUndo } from './queue';
import type { QueuePort } from './queue';
import type { DoorLists } from './useDoorLists';
import type { DoorSession } from './useDoorSession';
import type { ScanPipeline } from './useScanPipeline';

/** What the undo needs of the session, the pipeline and the lists (a fake fits in tests). */
export type UndoSession = Pick<
    DoorSession,
    | 'days'
    | 'checkedIn'
    | 'reentryPolicy'
    | 'pendingCount'
    | 'generation'
    | 'guarded'
    | 'requestFlush'
    | 'onFlushed'
>;
export type UndoPipeline = Pick<ScanPipeline, 'scanHistory' | 'reloadHistory'>;
export type UndoLists = Pick<DoorLists, 'nameTag'>;

/** Undo of the last check-in (spec §6.6) and what a refused cancellation puts back. */
export function useDoorUndo(
    session: UndoSession,
    pipeline: UndoPipeline,
    lists: UndoLists,
    port: QueuePort = idbPort,
) {
    function dayOf(scannedAt: string): string | null {
        return dayIdAt(session.days.value, new Date(scannedAt));
    }

    /** True once the undo is recorded (dropped or queued); false when nothing was done. */
    async function onUndo(clientScanId: string): Promise<boolean> {
        try {
            const entry = pipeline.scanHistory.value.find(
                (e) => e.client_scan_id === clientScanId,
            );

            if (entry === undefined) {
                return false;
            }

            const gen = session.generation.current();

            await requestUndo(
                clientScanId,
                operatorFields(lists.nameTag.value),
                port,
            );

            // A wipe meanwhile: nothing of this belongs to the next pairing.
            if (!session.generation.isCurrent(gen)) {
                return false;
            }

            forgetLocalAccept(
                session.checkedIn.value,
                entry.admission_id,
                session.reentryPolicy.value,
                dayOf(entry.scanned_at),
            );
            await pipeline.reloadHistory();
            session.pendingCount.value = (await pendingItems(port)).length;
            void session.guarded(session.requestFlush);

            return true;
        } catch (error) {
            console.error(error);

            return false;
        }
    }

    // A refused cancellation: the server still counts the entry. The entry is
    // read from the store (uploaded rows are kept there), not from the
    // pipeline's ref, so this does not depend on which flush hook runs first.
    // The pipeline's own flush hook reloads the history ref.
    async function settleRefused(outcome: {
        refusedCancellations: string[];
    }): Promise<void> {
        for (const scanId of outcome.refusedCancellations) {
            try {
                const entry = await port.getHistory(scanId);

                if (entry !== undefined) {
                    rememberLocalAccept(
                        session.checkedIn.value,
                        entry.admission_id,
                        session.reentryPolicy.value,
                        dayOf(entry.scanned_at),
                    );
                }
            } catch (error) {
                console.error(error);
            }
        }
    }

    session.onFlushed((outcome) => void settleRefused(outcome));

    return { onUndo, settleRefused };
}
