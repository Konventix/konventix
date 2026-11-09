import type { EventDoorCheck } from './checks';
import type { LockConfig } from './doorLock';
import type { EventDay, ReentryPolicy } from './evaluate';
import type { BadgeHandouts } from './handout';
import type { CrewMember } from './nameTag';
import type { CancelSubmission } from './queue';
import type { DeviceStation } from './station';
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
    /**
     * `hands_over_pickups`: the checkpoint is a pickup point (ADR-0087 point
     * 6) and the device offers the pickup mode. Absent from a server older
     * than the pickup mode, which then reads as "not a pickup point".
     * `station`: where on the event's plan the checkpoint stands (D-ADM-09),
     * null when it has none or the station left the plan; absent from a server
     * older than 0.35.0, which reads the same.
     */
    checkpoint: {
        id: string;
        name: string;
        hands_over_pickups?: boolean;
        station?: DeviceStation | null;
    };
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
    /**
     * Admission ids of the event's live crew tickets (D-CRW-01): not held to
     * the day calendar. Absent from a server older than #661.
     */
    crew_admissions?: string[];
    /**
     * What the guest gets after the scan (#759, D-BDG-24), resolved per ticket
     * type and for crew. Absent while the brand has set no badge rules and from
     * a server older than #759: the door then shows nothing, as before. `null`
     * clears a table the door holds.
     */
    badge_handouts?: BadgeHandouts | null;
    /**
     * The door's PIN lock (#657): `null` = none, absent from a server older
     * than the lock, which then leaves the stored lock as it is.
     */
    lock?: LockConfig | null;
};

export type CancelReason =
    | 'not_found'
    | 'other_device'
    | 'too_late'
    | 'not_accepted'
    | 'already_cancelled';

export type CancelResult = {
    client_cancel_id: string;
    result: 'cancelled' | 'refused';
    reason: CancelReason | null;
};

export type CancelResponse = {
    results: CancelResult[];
    cancelled: number;
    refused: number;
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

export type AdmissionCheckInBody = OperatorTag & {
    client_scan_id: string;
    scanned_at: string;
    /** `source: 'event'` only on event-wide answers; ticket-type answers omit it. */
    conditions_checked: Array<{
        key: string;
        outcome: 'confirmed' | 'refused';
        source?: 'event';
    }>;
};

/**
 * A pickup handover (ADR-0087 point 6): per line the units going out now and
 * the line's handed-over count as this device saw it, so a resend after a lost
 * answer is refused instead of handing the units out twice.
 */
export type PickupHandOverBody = OperatorTag & {
    code: string;
    lines: Array<{
        order_line_id: string;
        quantity: number;
        handed_over: number;
    }>;
    age_confirmed: boolean;
};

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

/**
 * The API answered, but not with success or 401: 404 (foreign admission),
 * 409 (a reused client_scan_id with a different answer), 422 (invalid
 * answers), 429 (rate limit). The status lets the UI say "try again" or
 * "not recorded".
 */
export class EntranceApiError extends Error {
    constructor(
        message: string,
        readonly status: number,
    ) {
        super(message);
        this.name = 'EntranceApiError';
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

    /** Callers chunk (queue.ts BATCH_SIZE); the slice is a last guard against the server's `max:500`. */
    async submitCancellations(
        items: CancelSubmission[],
    ): Promise<CancelResponse> {
        return this.request<CancelResponse>(
            'POST',
            '/api/entrance/cancellations',
            { cancellations: items.slice(0, 500) },
        );
    }

    /**
     * Online name search (spec §5.5). Uncached on the wire as well as by the
     * server's `no-store`; the answer is for the screen and is never stored.
     * The caller's signal cancels the request (typing fast).
     */
    async search(
        query: string,
        operator: OperatorTag,
        signal?: AbortSignal,
    ): Promise<Konventix.Admission.Data.EntranceSearchResultData[]> {
        const params = new URLSearchParams({ q: query });

        if (operator.operator_user_id) {
            params.set('operator_user_id', operator.operator_user_id);
        }

        if (operator.operator_label) {
            params.set('operator_label', operator.operator_label);
        }

        const body = await this.request<{
            results: Konventix.Admission.Data.EntranceSearchResultData[];
        }>('GET', `/api/entrance/search?${params.toString()}`, undefined, {
            signal,
            cache: 'no-store',
        });

        return body.results;
    }

    /** Check a guest in or out by admission id (spec §5.6); the answer is the verdict. */
    async checkInAdmission(
        admissionId: string,
        direction: 'in' | 'out',
        body: AdmissionCheckInBody,
    ): Promise<Konventix.Admission.Data.EntranceVerdictData> {
        return this.request<Konventix.Admission.Data.EntranceVerdictData>(
            'POST',
            `/api/entrance/admissions/${encodeURIComponent(admissionId)}/check-${direction}`,
            body,
        );
    }

    /**
     * Looks a pre-order up by its pickup code (ADR-0087 point 6). POST, so the
     * code never sits in a URL; uncached on the wire as the server's
     * `no-store` asks, because the answer names the buyer. A 404 (no paid
     * pickup order with that code at this event) rejects with
     * `EntranceApiError`, like 403 (not a pickup point) and 503 (unavailable).
     */
    async lookupPickup(
        code: string,
        operator: OperatorTag,
        signal?: AbortSignal,
    ): Promise<Konventix.Platform.Fulfillment.PickupHandoverViewData> {
        const body = await this.request<{
            order: Konventix.Platform.Fulfillment.PickupHandoverViewData;
        }>(
            'POST',
            '/api/entrance/pickups/lookup',
            { code, ...operator },
            { signal, cache: 'no-store' },
        );

        return body.order;
    }

    /**
     * Hands units of a pre-order over. A refusal (age not confirmed, changed
     * meanwhile, too many) is an ordinary answer with `handedOver: false`.
     */
    async handOverPickup(
        body: PickupHandOverBody,
    ): Promise<Konventix.Platform.Fulfillment.PickupHandoverResultData> {
        return this.request<Konventix.Platform.Fulfillment.PickupHandoverResultData>(
            'POST',
            '/api/entrance/pickups/hand-over',
            body,
            { cache: 'no-store' },
        );
    }

    /**
     * The device revokes its own token (the "Reset device" button). Resolves
     * on 204; a 401 throws `DeviceRejectedError` (the token is already
     * revoked, which is what the caller wanted), anything else rejects.
     */
    async revokeSelf(): Promise<void> {
        await this.request<void>('POST', '/api/entrance/device/revoke');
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
        init: { signal?: AbortSignal; cache?: RequestCache } = {},
    ): Promise<T> {
        // AbortSignal.timeout() does not exist before Safari/iOS 16, and the
        // door tablets are not all new. WLAN up, no uplink: a hung request
        // would hold the serialised flush (and the "Synced" pill) until the
        // browser gives up.
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
        // The caller's signal is chained into the request's own controller,
        // never handed to fetch instead of it: the timeout must stay armed.
        const onCallerAbort = (): void => controller.abort();

        if (init.signal?.aborted) {
            controller.abort();
        } else {
            init.signal?.addEventListener('abort', onCallerAbort, {
                once: true,
            });
        }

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
                cache: init.cache,
                signal: controller.signal,
            });

            if (response.status === 401) {
                throw new DeviceRejectedError(this.deviceToken);
            }

            if (!response.ok) {
                throw new EntranceApiError(
                    `Entrance API ${method} ${path} failed with ${response.status}`,
                    response.status,
                );
            }

            if (response.status === 204) {
                return undefined as T;
            }

            return (await response.json()) as T;
        } finally {
            clearTimeout(timer);
            init.signal?.removeEventListener('abort', onCallerAbort);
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
