import type { ScanHistoryEntry } from './store';

/** Spec 6.4 / D-ENT-06: five minutes on the device clock; the server judges the same two device timestamps. */
export const UNDO_WINDOW_MS = 5 * 60 * 1000;

export type UndoCandidate = {
    client_scan_id: string;
    ticket_reference: string;
    remaining_ms: number;
};

/**
 * The one check-in the undo strip may offer: the device's newest accepted
 * scan, if it is a check-in that is not undone yet and is younger than the
 * window. An undone or older entry never becomes the candidate in its place:
 * undo reaches back one scan, not through the history. It keys on
 * `client_scan_id`, never the token (search check-ins have token '').
 */
export function undoCandidate(
    history: ScanHistoryEntry[],
    now: Date,
): UndoCandidate | null {
    let newest: ScanHistoryEntry | null = null;

    for (const candidate of history) {
        if (
            candidate.accepted &&
            (newest === null ||
                Date.parse(candidate.scanned_at) >=
                    Date.parse(newest.scanned_at))
        ) {
            newest = candidate;
        }
    }

    if (
        newest === null ||
        newest.direction !== 'in' ||
        newest.cancelled === true
    ) {
        return null;
    }

    const remaining =
        UNDO_WINDOW_MS - (now.getTime() - Date.parse(newest.scanned_at));

    return remaining > 0
        ? {
              client_scan_id: newest.client_scan_id,
              ticket_reference: newest.ticket_reference,
              remaining_ms: remaining,
          }
        : null;
}
