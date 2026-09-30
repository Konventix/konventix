import type { ConditionOutcome, DoorCondition } from './store';

/**
 * What the door asks about a guest (spec §6.4). Two kinds, one list:
 * the admission's own ADR-0066 document checks (`source: 'type'`) and the
 * event-wide checks the operator declared (`source: 'event'`, D-ENT-05).
 * Pure, so the rules are provable without a device.
 *
 * An event check with scope `first_entry` (wristband, deposit) is owed only
 * while the device knows no earlier accepted entry for the admission — from
 * the delta feed or from its own scan history. That is a device-side
 * approximation of what the console works out on the server; the server
 * still accepts the scan either way ("not done" is recorded and admits).
 */
export type EventDoorCheck = {
    key: string;
    label: string;
    scope: 'first_entry' | 'every_entry';
};

export type OwedCheck = {
    key: string;
    label: string;
    hint: string | null;
    source: 'type' | 'event';
};

/** The slice of a `ScanHistoryEntry` the entry test needs. */
export type HistoryRow = {
    admission_id: string;
    direction: 'in' | 'out';
    accepted: boolean;
    /** The undo of this check-in was sent or queued, so it no longer counts as an entry. */
    cancelled?: true;
};

export function owedChecks(
    typeConditions: DoorCondition[],
    eventChecks: EventDoorCheck[],
    knownEntered: boolean,
): OwedCheck[] {
    const owed: OwedCheck[] = typeConditions.map((condition) => ({
        key: condition.key,
        label: condition.label,
        hint: condition.document_hint,
        source: 'type',
    }));

    for (const check of eventChecks) {
        // A key already owed (type wins) is not asked twice: outcomes stay unique per key.
        if (owed.some((o) => o.key === check.key)) {
            continue;
        }

        if (check.scope === 'first_entry' && knownEntered) {
            continue;
        }

        owed.push({
            key: check.key,
            label: check.label,
            hint: null,
            source: 'event',
        });
    }

    return owed;
}

/**
 * Whether this device has any reason to think the admission entered before:
 * the feed lists it as checked in (another device, or this one after a sync),
 * or this device's own history holds an accepted IN for it. A rejected scan
 * and an OUT scan are not entries.
 */
export function hasKnownEntry(
    admissionId: string,
    feedEntered: ReadonlySet<string>,
    history: readonly HistoryRow[],
): boolean {
    return (
        feedEntered.has(admissionId) ||
        history.some(
            (row) =>
                row.admission_id === admissionId &&
                row.direction === 'in' &&
                row.accepted &&
                row.cancelled !== true,
        )
    );
}

/**
 * The answers to upload, in the order the checks were shown. An event answer
 * is tagged so the server files it under the event list; a ticket answer
 * keeps the ADR-0066 `{key, outcome}` shape. Only checks that were owed and
 * answered appear — a check nobody got to uploads as "nothing was checked".
 */
export function outcomesFor(
    owed: readonly OwedCheck[],
    answers: Readonly<Record<string, 'confirmed' | 'refused'>>,
): ConditionOutcome[] {
    const outcomes: ConditionOutcome[] = [];

    for (const check of owed) {
        const outcome = answers[check.key];

        if (outcome === undefined) {
            continue;
        }

        outcomes.push(
            check.source === 'event'
                ? { key: check.key, outcome, source: 'event' }
                : { key: check.key, outcome },
        );
    }

    return outcomes;
}
