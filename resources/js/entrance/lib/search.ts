import type { Decision, RejectionReason } from './evaluate';
import type { ScanHistoryEntry } from './store';

/**
 * The pure half of the door search (entrance PWA design §6.5, D-ENT-04),
 * kept out of the Vue sheet so it can be tested and so the sheet has no way
 * to reach a store: everything here takes plain values and returns plain
 * values, and nothing touches IndexedDB.
 */

/** Same floor as the server (`SearchEntranceAdmissions::MIN_LENGTH`). */
export const MIN_QUERY_LENGTH = 3;

/**
 * The server matches a ticket reference only from four characters on
 * (`SearchEntranceAdmissions::REFERENCE_MIN_LENGTH`): a shorter fragment
 * would hit random ids. Offline matching follows the same floor.
 */
export const REFERENCE_MIN_LENGTH = 4;

const DEFAULT_LIMIT = 10;

/**
 * A ticket reference the way a guest reads it out, reduced to what
 * `Support\TicketReference::searchFragment()` reduces it to plus upper case:
 * no whitespace, no dash. `ab12 cd34`, `AB12-CD34` and `ab12cd34` are one
 * thing.
 */
export function normalizeReference(input: string): string {
    return input.replace(/[\s-]+/g, '').toUpperCase();
}

/**
 * Whether a query is long enough to send or match: three characters once the
 * handle sigil and separators are gone.
 */
export function isSearchable(query: string): boolean {
    return (
        normalizeReference(query.trim().replace(/^@+/, '')).length >=
        MIN_QUERY_LENGTH
    );
}

export type OfflineHit = {
    admissionId: string;
    ticketReference: string;
    /** The stored token; the caller runs it through the normal offline evaluation. */
    token: string;
    scannedAt: string;
    lastDirection: 'in' | 'out';
    accepted: boolean;
};

/**
 * Offline search (spec §6.5): the query is matched against the ticket
 * references of this device's own scan history and nothing else — no names
 * exist on the device. One hit per admission (its newest scan), newest
 * first. An entry without a token (a guest checked in by name) cannot be run
 * through the offline evaluation and is skipped.
 */
export function matchHistory(
    history: ScanHistoryEntry[],
    query: string,
    limit: number = DEFAULT_LIMIT,
): OfflineHit[] {
    const needle = normalizeReference(query);

    if (!isSearchable(query) || needle.length < REFERENCE_MIN_LENGTH) {
        return [];
    }

    const newest = new Map<string, ScanHistoryEntry>();

    for (const entry of history) {
        if (
            entry.token === '' ||
            !normalizeReference(entry.ticket_reference).includes(needle)
        ) {
            continue;
        }

        const seen = newest.get(entry.admission_id);

        if (
            seen === undefined ||
            Date.parse(entry.scanned_at) > Date.parse(seen.scanned_at)
        ) {
            newest.set(entry.admission_id, entry);
        }
    }

    return [...newest.values()]
        .sort((a, b) => Date.parse(b.scanned_at) - Date.parse(a.scanned_at))
        .slice(0, limit)
        .map((entry) => ({
            admissionId: entry.admission_id,
            ticketReference: entry.ticket_reference,
            token: entry.token,
            scannedAt: entry.scanned_at,
            lastDirection: entry.direction,
            accepted: entry.accepted,
        }));
}

/**
 * The server's verdict for a check-in by name, as the `Decision` the verdict
 * overlay already renders for a scan. The reason code is the server core's
 * own, the same vocabulary `evaluateScan` produces offline.
 */
export function verdictToDecision(
    verdict: Konventix.Admission.Data.EntranceVerdictData,
): Decision {
    if (verdict.result === 'accepted') {
        return {
            accepted: true,
            admissionId: verdict.admissionId,
            dayId: verdict.dayId,
        };
    }

    return {
        accepted: false,
        admissionId: verdict.admissionId,
        dayId: verdict.dayId,
        reason: (verdict.reasonCode ??
            'admission_not_valid') as RejectionReason,
    };
}

/**
 * The input `lib/verdict.ts` `buildVerdict()` takes for a check-in by name.
 * `checks` is empty on purpose: the sheet already collected the answers and
 * the server has recorded them, so the verdict is green or red, never yellow.
 * The overlay's reference comes from `ticketReference(admissionId)`, the same
 * as for a scan; the type label is the server's.
 */
export function verdictInput(
    verdict: Konventix.Admission.Data.EntranceVerdictData,
): {
    decision: Decision;
    direction: 'in' | 'out';
    checks: [];
    ticketType: string;
    clientScanId: string;
} {
    return {
        decision: verdictToDecision(verdict),
        direction: verdict.direction,
        checks: [],
        ticketType: verdict.typeLabel,
        clientScanId: verdict.clientScanId,
    };
}

/**
 * "Only the latest request counts": a person typing fires a request per
 * pause, and a slow answer for `ann` must not overwrite the answer for
 * `anna`. `begin()` starts a request and returns a check to run after each
 * await.
 */
export function latestWins(): { begin(): () => boolean } {
    let latest = 0;

    return {
        begin(): () => boolean {
            const mine = ++latest;

            return () => mine === latest;
        },
    };
}
