import type { EventDoorCheck } from './checks';
import type { EventDay, ReentryPolicy } from './evaluate';
import type { CrewMember } from './nameTag';
import type { ConditionOutcome, DoorCondition } from './store';
import type { SigningKey } from './token';

/**
 * The entrance API client (ADR-0033). Talks to the three endpoints Slice 5a
 * built, authenticating with the device's own bearer token.
 *
 * Every call here is allowed to fail. A door with no uplink is the normal
 * operating condition this whole client exists for, so a rejected fetch marks
 * the state stale and nothing more — it never blocks a scan and never
 * surfaces as an error the operator has to dismiss.
 */

/** Where a freshly paired device finds out what it is (entrance PWA design §5.2). */
export type DeviceContext = {
    event: { id: string; name: string; timezone: string };
    checkpoint: { id: string; name: string };
    device: { label: string; expires_at: string | null };
};

export type DeltaResponse = DeviceContext & {
    since: number;
    next: number;
    entries: Array<{
        admission_id: string;
        kind: string;
        /**
         * Carried by `token_superseded` (`{hash}`) and, since ADR-0066
         * §6.4, by `entry_conditions` (`{conditions}`). The other kinds
         * need none.
         */
        payload?: {
            hash?: string;
            conditions?: DoorCondition[];
        } | null;
    }>;
    reentry_policy: ReentryPolicy;
    days: EventDay[];
    poll_seconds: number;
    stale_after_seconds: number;
    /** Absent from a server older than 0.13; the app then keeps what it has stored. */
    door_checks?: EventDoorCheck[];
    crew?: CrewMember[];
};

export type OperatorTag = {
    operator_user_id?: string | null;
    operator_label?: string | null;
};

export type ScanSubmission = {
    token: string;
    client_scan_id: string;
    scanned_at: string;
    direction: 'in' | 'out';
    /** What the door answered to this scan's document checks (ADR-0066 §6.4). */
    conditions_checked: ConditionOutcome[];
} & OperatorTag;

export type ScanResult = {
    client_scan_id: string;
    result: 'accepted' | 'rejected';
    reason_code: string | null;
    duplicate: boolean;
};

export type SyncResponse = {
    results: ScanResult[];
    accepted: number;
    rejected: number;
    duplicates: number;
};

/**
 * The server said 401: the token is unknown, revoked or expired (the API
 * answers all three the same way). The app treats any 401 as "this device is
 * no longer paired": it wipes everything and returns to the pairing screen
 * (entrance PWA design §5.1).
 */
export class DeviceRejectedError extends Error {
    /**
     * @param token The token that was sent and rejected. Another window may
     *              have paired a newer token since, so a wipe must compare it
     *              with the stored one first (see `wipeIfRejectedIsCurrent`).
     */
    constructor(public readonly token: string) {
        super('The entrance API rejected this device.');
        this.name = 'DeviceRejectedError';
    }
}

/** A request that has not answered by then is a failed request (see `request`). */
const REQUEST_TIMEOUT_MS = 15_000;

export class EntranceApi {
    constructor(
        private readonly baseUrl: string,
        private readonly deviceToken: string,
    ) {}

    async signingKeys(): Promise<SigningKey[]> {
        const body = await this.request<{ keys: SigningKey[] }>(
            'GET',
            '/api/entrance/signing-keys',
        );

        return body.keys;
    }

    async delta(since: number): Promise<DeltaResponse> {
        return this.request<DeltaResponse>(
            'GET',
            `/api/entrance/delta?since=${since}`,
        );
    }

    /**
     * Sends what it is given: callers chunk (queue.ts BATCH_SIZE, matching
     * the server's own `max:500` validation). Truncating here silently lost
     * the tail of a long outage.
     */
    async submitScans(scans: ScanSubmission[]): Promise<SyncResponse> {
        return this.request<SyncResponse>('POST', '/api/entrance/scans', {
            scans,
        });
    }

    /**
     * Sends the request and returns the parsed JSON body. The abort timer
     * stays armed until the body has been read: a server that sends headers
     * and then stalls must not hold the serialised flush either.
     */
    private async request<T>(
        method: string,
        path: string,
        body?: unknown,
    ): Promise<T> {
        // AbortSignal.timeout() does not exist before Safari/iOS 16, and the
        // door tablets are not all new. WLAN up, no uplink: a hung request
        // would hold the serialised flush (and the "Synced" pill) until the
        // browser gives up.
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);

        try {
            const response = await fetch(`${this.baseUrl}${path}`, {
                method,
                headers: {
                    Authorization: `Bearer ${this.deviceToken}`,
                    Accept: 'application/json',
                    ...(body === undefined
                        ? {}
                        : { 'Content-Type': 'application/json' }),
                },
                body: body === undefined ? undefined : JSON.stringify(body),
                signal: controller.signal,
            });

            if (response.status === 401) {
                throw new DeviceRejectedError(this.deviceToken);
            }

            if (!response.ok) {
                throw new Error(
                    `Entrance API ${method} ${path} failed with ${response.status}`,
                );
            }

            return (await response.json()) as T;
        } finally {
            clearTimeout(timer);
        }
    }
}

/**
 * Whether the device should now consider its delta stale and say so.
 *
 * Staleness does not close the door — it degrades the door to signature-only,
 * which ADR-0033 is explicit about: "it never degrades to a closed door". The
 * only thing that changes is what door staff are told.
 */
export function isStale(
    lastSyncedAt: Date | null,
    staleAfterSeconds: number,
    now: Date,
): boolean {
    if (lastSyncedAt === null) {
        return true;
    }

    return (now.getTime() - lastSyncedAt.getTime()) / 1000 > staleAfterSeconds;
}
