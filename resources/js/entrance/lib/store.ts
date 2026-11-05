/**
 * The door's local state (ADR-0033). Hand-rolled over IndexedDB rather than
 * pulling in a wrapper: three object stores and no queries beyond get/put is
 * not enough surface to justify a dependency on hardware that has to keep
 * working for a weekend without an uplink.
 *
 * What is stored is deliberately **PII-free**, mirroring the feed itself:
 * opaque admission ULIDs, public keys, the event-day calendar, and the
 * device's own buffered scans. (The personal data a device holds are the crew
 * list and the names typed at the door, ADR-0033 amendments: staff, not
 * attendees.) A lost scanner leaks nothing about attendees —
 * that is the whole reason ADR-0033 chose Option C over a manifest download.
 */

import type { CancelSubmission } from './queue';

const DB_NAME = 'konventix-entrance';
const DB_VERSION = 4;

export const STORE_STATE = 'state';
export const STORE_DELTA = 'delta';
export const STORE_SCANS = 'scans';
export const STORE_CONDITIONS = 'conditions';
export const STORE_HISTORY = 'history';
export const STORE_REJECTED = 'rejected';
export const STORE_CANCELS = 'cancels';

/**
 * One document check this admission owes at the door (ADR-0066 §6.4). The
 * label and the hint are what staff read — "Document check — Student ID" —
 * and the key is what the outcome is reported under.
 */
export type DoorCondition = {
    key: string;
    label: string;
    document_hint: string | null;
};

export type ConditionOutcome = {
    key: string;
    outcome: 'confirmed' | 'refused';
    /** `'event'` for an event-wide check (D-ENT-05); absent for an ADR-0066 type check. */
    source?: 'type' | 'event';
};

export type BufferedScan = {
    client_scan_id: string;
    token: string;
    scanned_at: string;
    direction: 'in' | 'out';
    /** What the door decided locally, so a reconciliation mismatch is visible. */
    local_result: 'accepted' | 'rejected';
    local_reason: string | null;
    /**
     * What staff answered to this scan's document checks, uploaded with the
     * scan itself (ADR-0066 §6.4). Empty for every scan that checks nothing.
     */
    conditions_checked: ConditionOutcome[];
    /**
     * 1 while a check is still on screen waiting for an answer. Such a row
     * is buffered but deliberately NOT uploaded yet: the outcome belongs to
     * the scan, and `RecordScan` is idempotent per `client_scan_id`, so a
     * scan sent before the answer exists could never carry it afterwards.
     * The next scan, or an answer, releases it.
     */
    awaiting_conditions: 0 | 1;
    /** The name tag at the moment of the scan (spec 6.2): a crew member's id, or a typed label. */
    operator_user_id?: string | null;
    operator_label?: string | null;
    /**
     * 1 once a flush started uploading this scan. The answer may have been
     * lost after the server wrote it, so such a scan can no longer be dropped
     * locally: its undo is a cancellation queued behind it.
     */
    attempted?: 1;
    /** 1 once the server answered this scan `rejected`; an undo of it has nothing to cancel. */
    rejected_by_server?: 1;
    synced: 0 | 1;
};

/** What this device did, for offline ticket-code search and the undo strip. PII-free: ids, references, tokens. */
export type ScanHistoryEntry = {
    client_scan_id: string;
    admission_id: string;
    ticket_reference: string;
    token: string;
    direction: 'in' | 'out';
    scanned_at: string;
    accepted: boolean;
    synced: boolean;
    /** The undo of this check-in was sent or queued; it no longer counts as an entry. */
    cancelled?: true;
};

/** A scan the door admitted and the server refused (spec 5.3), shown until seen. */
export type RejectedAfterSync = {
    client_scan_id: string;
    ticket_reference: string | null;
    reason_code: string | null;
    at: string;
    seen: boolean;
};

let connection: Promise<IDBDatabase> | null = null;

/**
 * One connection per page, opened lazily and reused: every call used to open
 * (and leak) its own, and a leaked connection from another tab blocks the
 * next `DB_VERSION` upgrade. When another tab or window wants to upgrade, this
 * one closes and reloads so the door comes back on the new schema.
 */
function open(): Promise<IDBDatabase> {
    if (connection !== null) {
        return connection;
    }

    const opening = new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, DB_VERSION);

        request.onupgradeneeded = () => {
            const db = request.result;

            if (!db.objectStoreNames.contains(STORE_STATE)) {
                db.createObjectStore(STORE_STATE);
            }

            if (!db.objectStoreNames.contains(STORE_DELTA)) {
                // Keyed by admission id; the value carries the kind, so a
                // later `checked_in` for an already-`revoked` admission
                // cannot resurrect it out of order.
                db.createObjectStore(STORE_DELTA, { keyPath: 'admission_id' });
            }

            if (!db.objectStoreNames.contains(STORE_SCANS)) {
                const scans = db.createObjectStore(STORE_SCANS, {
                    keyPath: 'client_scan_id',
                });
                scans.createIndex('synced', 'synced');
            }

            // Its own store rather than a fourth kind in STORE_DELTA, which
            // is keyed by admission id: a later `revoked` row for the same
            // admission would otherwise overwrite the conditions, and the
            // conditions would resurrect a revoked admission.
            if (!db.objectStoreNames.contains(STORE_CONDITIONS)) {
                db.createObjectStore(STORE_CONDITIONS, {
                    keyPath: 'admission_id',
                });
            }

            if (!db.objectStoreNames.contains(STORE_HISTORY)) {
                db.createObjectStore(STORE_HISTORY, {
                    keyPath: 'client_scan_id',
                });
            }

            if (!db.objectStoreNames.contains(STORE_REJECTED)) {
                db.createObjectStore(STORE_REJECTED, {
                    keyPath: 'client_scan_id',
                });
            }

            // Undo requests waiting for their scan to be answered (D-ENT-06).
            if (!db.objectStoreNames.contains(STORE_CANCELS)) {
                db.createObjectStore(STORE_CANCELS, {
                    keyPath: 'client_cancel_id',
                });
            }
        };

        request.onsuccess = () => {
            const db = request.result;

            db.onversionchange = () => {
                db.close();
                connection = null;

                if (typeof location !== 'undefined') {
                    location.reload();
                }
            };
            // The browser closed it (storage cleared, crash): open afresh.
            db.onclose = () => {
                connection = null;
            };

            resolve(db);
        };
        request.onerror = () => reject(request.error);
        // Another connection has not closed for our upgrade. It is told to
        // through its own `onversionchange`; the request resolves when it does.
        request.onblocked = () => undefined;
    });

    connection = opening;
    // A failed open must not be cached, or the door never recovers.
    opening.catch(() => {
        if (connection === opening) {
            connection = null;
        }
    });

    return opening;
}

function tx<T>(
    store: string,
    mode: IDBTransactionMode,
    run: (s: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    return open().then(
        (db) =>
            new Promise<T>((resolve, reject) => {
                const request = run(
                    db.transaction(store, mode).objectStore(store),
                );
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            }),
    );
}

export function putState<T>(key: string, value: T): Promise<IDBValidKey> {
    return tx(STORE_STATE, 'readwrite', (s) => s.put(value, key));
}

/** Removes one state key; used to take back a write that lost a race with a wipe. */
export function deleteState(key: string): Promise<undefined> {
    return tx<undefined>(
        STORE_STATE,
        'readwrite',
        (s) => s.delete(key) as IDBRequest<undefined>,
    );
}

export function getState<T>(key: string): Promise<T | undefined> {
    return tx<T | undefined>(
        STORE_STATE,
        'readonly',
        (s) => s.get(key) as IDBRequest<T | undefined>,
    );
}

export function putDeltaEntry(entry: {
    admission_id: string;
    kind: string;
}): Promise<IDBValidKey> {
    return tx(STORE_DELTA, 'readwrite', (s) => s.put(entry));
}

export function allDeltaEntries(): Promise<
    Array<{ admission_id: string; kind: string }>
> {
    return tx(
        STORE_DELTA,
        'readonly',
        (s) =>
            s.getAll() as IDBRequest<
                Array<{ admission_id: string; kind: string }>
            >,
    );
}

export function putConditions(entry: {
    admission_id: string;
    conditions: DoorCondition[];
}): Promise<IDBValidKey> {
    return tx(STORE_CONDITIONS, 'readwrite', (s) => s.put(entry));
}

export function allConditions(): Promise<
    Array<{ admission_id: string; conditions: DoorCondition[] }>
> {
    return tx(
        STORE_CONDITIONS,
        'readonly',
        (s) =>
            s.getAll() as IDBRequest<
                Array<{ admission_id: string; conditions: DoorCondition[] }>
            >,
    );
}

export function bufferScan(scan: BufferedScan): Promise<IDBValidKey> {
    return tx(STORE_SCANS, 'readwrite', (s) => s.put(scan));
}

/**
 * Ready to upload: never synced, and not still waiting for a door staffer to
 * answer its document check.
 */
export function pendingScans(): Promise<BufferedScan[]> {
    return tx(
        STORE_SCANS,
        'readonly',
        (s) => s.getAll() as IDBRequest<BufferedScan[]>,
    ).then((scans) =>
        scans.filter(
            (scan) => scan.synced === 0 && scan.awaiting_conditions !== 1,
        ),
    );
}

/**
 * Attaches what staff answered and releases the scan for upload. A scan the
 * device has already sent is left alone: the server decided it, and
 * `RecordScan` would answer a second delivery with the check-in it already
 * wrote rather than with the outcome.
 */
export async function resolveConditions(
    clientScanId: string,
    outcomes: ConditionOutcome[],
): Promise<void> {
    const existing = await tx<BufferedScan | undefined>(
        STORE_SCANS,
        'readonly',
        (s) => s.get(clientScanId) as IDBRequest<BufferedScan | undefined>,
    );

    if (existing === undefined || existing.synced === 1) {
        return;
    }

    await tx(STORE_SCANS, 'readwrite', (s) =>
        s.put({
            ...existing,
            conditions_checked: outcomes,
            awaiting_conditions: 0,
        }),
    );
}

/**
 * Marks delivered scans synced rather than deleting them: a device that has
 * uploaded its buffer should still be able to show door staff what it did
 * during the outage.
 */
export async function markSynced(ids: string[]): Promise<void> {
    const db = await open();
    const store = db
        .transaction(STORE_SCANS, 'readwrite')
        .objectStore(STORE_SCANS);

    for (const id of ids) {
        const existing = await new Promise<BufferedScan | undefined>(
            (resolve, reject) => {
                const request = store.get(id) as IDBRequest<
                    BufferedScan | undefined
                >;
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => reject(request.error);
            },
        );

        if (existing !== undefined) {
            store.put({ ...existing, synced: 1 });
        }
    }
}

export const putHistory = (entry: ScanHistoryEntry) =>
    tx(STORE_HISTORY, 'readwrite', (s) => s.put(entry));
export const getHistory = (id: string) =>
    tx<ScanHistoryEntry | undefined>(
        STORE_HISTORY,
        'readonly',
        (s) => s.get(id) as IDBRequest<ScanHistoryEntry | undefined>,
    );
export const allHistory = () =>
    tx<ScanHistoryEntry[]>(
        STORE_HISTORY,
        'readonly',
        (s) => s.getAll() as IDBRequest<ScanHistoryEntry[]>,
    );
export const deleteHistory = (id: string) =>
    tx(STORE_HISTORY, 'readwrite', (s) => s.delete(id));
export const getScan = (id: string) =>
    tx<BufferedScan | undefined>(
        STORE_SCANS,
        'readonly',
        (s) => s.get(id) as IDBRequest<BufferedScan | undefined>,
    );
export const allScans = () =>
    tx<BufferedScan[]>(
        STORE_SCANS,
        'readonly',
        (s) => s.getAll() as IDBRequest<BufferedScan[]>,
    );
export const deleteScan = (id: string) =>
    tx(STORE_SCANS, 'readwrite', (s) => s.delete(id));
export const putRejected = (entry: RejectedAfterSync) =>
    tx(STORE_REJECTED, 'readwrite', (s) => s.put(entry));
export const allRejected = () =>
    tx<RejectedAfterSync[]>(
        STORE_REJECTED,
        'readonly',
        (s) => s.getAll() as IDBRequest<RejectedAfterSync[]>,
    );

export async function markHistorySynced(ids: string[]): Promise<void> {
    for (const id of ids) {
        const existing = await getHistory(id);

        if (existing !== undefined) {
            await putHistory({ ...existing, synced: true });
        }
    }
}

export async function markAllRejectedSeen(): Promise<void> {
    for (const entry of await allRejected()) {
        if (!entry.seen) {
            await putRejected({ ...entry, seen: true });
        }
    }
}

export const putCancel = (item: CancelSubmission) =>
    tx(STORE_CANCELS, 'readwrite', (s) => s.put(item));
export const allCancels = () =>
    tx<CancelSubmission[]>(
        STORE_CANCELS,
        'readonly',
        (s) => s.getAll() as IDBRequest<CancelSubmission[]>,
    );
export const deleteCancel = (id: string) =>
    tx(STORE_CANCELS, 'readwrite', (s) => s.delete(id));

export async function markHistoryCancelled(
    clientScanId: string,
    cancelled: boolean,
): Promise<void> {
    const existing = await getHistory(clientScanId);

    if (existing !== undefined) {
        const updated: ScanHistoryEntry = { ...existing };

        if (cancelled) {
            updated.cancelled = true;
        } else {
            delete updated.cancelled;
        }

        await putHistory(updated);
    }
}

/**
 * Removes the stored `checked_in` entry of an admission when a cancellation
 * arrives, and only that kind: a stored `revoked` must survive.
 */
export async function deleteDeltaEntryIfKind(
    admissionId: string,
    kind: string,
): Promise<void> {
    const existing = await tx<
        { admission_id: string; kind: string } | undefined
    >(
        STORE_DELTA,
        'readonly',
        (s) =>
            s.get(admissionId) as IDBRequest<
                { admission_id: string; kind: string } | undefined
            >,
    );

    if (existing?.kind === kind) {
        await tx(STORE_DELTA, 'readwrite', (s) => s.delete(admissionId));
    }
}

const KEY_DEVICE_TOKEN = 'device_token';
const LEGACY_TOKEN_KEY = 'entrance.device_token';
const LEGACY_EVENT_KEY = 'entrance.event_id';

/** `localStorage` can be absent or throw (private windows); the door then simply has no legacy token. */
function legacyItem(key: string): string | null {
    try {
        return globalThis.localStorage?.getItem(key) ?? null;
    } catch {
        return null;
    }
}

function removeLegacyItems(): void {
    try {
        globalThis.localStorage?.removeItem(LEGACY_TOKEN_KEY);
        globalThis.localStorage?.removeItem(LEGACY_EVENT_KEY);
    } catch {
        // Nothing to remove where storage is unavailable.
    }
}

/**
 * The device's bearer token, or null when the device is not paired. It lives
 * in IndexedDB next to the rest of the device's state so that one wipe removes
 * everything (entrance PWA design §5.1). A device enrolled before pairing
 * existed still has its token in `localStorage`: it is moved over once and
 * the old keys are removed, so it keeps working without a re-pair.
 */
export async function getDeviceToken(): Promise<string | null> {
    const stored = await getState<string>(KEY_DEVICE_TOKEN);

    if (typeof stored === 'string' && stored !== '') {
        return stored;
    }

    const legacy = (legacyItem(LEGACY_TOKEN_KEY) ?? '').trim();

    if (legacy === '') {
        return null;
    }

    await setDeviceToken(legacy);
    removeLegacyItems();

    return legacy;
}

export async function setDeviceToken(token: string): Promise<void> {
    await putState(KEY_DEVICE_TOKEN, token);
}

/**
 * Forgets everything this device knows: token, keys, cursor, delta, queue,
 * conditions and — in later slices — crew list and scan history. Clears every
 * object store the database has rather than a hand-kept list, so a store a
 * later version adds is covered without touching this function.
 */
export async function wipeAll(): Promise<void> {
    const db = await open();
    // Every store the database has, not a hand-kept list: a store added by a
    // later version must never survive a 401 (history and rejected did not
    // exist when this was first written).
    const names = Array.from(db.objectStoreNames);

    if (names.length > 0) {
        await new Promise<void>((resolve, reject) => {
            const transaction = db.transaction(names, 'readwrite');

            for (const name of names) {
                transaction.objectStore(name).clear();
            }

            transaction.oncomplete = () => resolve();
            transaction.onerror = () => reject(transaction.error);
            transaction.onabort = () => reject(transaction.error);
        });
    }

    removeLegacyItems();
}
