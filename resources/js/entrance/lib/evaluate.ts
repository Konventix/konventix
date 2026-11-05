import { admitsOnDay, isExpired, verifyToken } from './token';
import type { SigningKey } from './token';

/**
 * The door's local decision (ADR-0033). Positive decisions come from the
 * signature; negative ones the signature cannot make come from the synced
 * delta.
 *
 * **The check order deliberately mirrors `Konventix\Admission\Actions\RecordScan`**
 * — signature, expiry, event, day-scope, revocation, re-entry — so a scan
 * decided here offline and the same scan decided on the server later produce
 * the same `reason_code`. If the two ever diverge, an attendee turned away at
 * the door would be recorded as admitted on reconciliation, or vice versa.
 *
 * Reason codes are copied verbatim from
 * `Konventix\Admission\Enums\CheckInRejectionReason`. `evaluate.test.ts` pins
 * them against that enum's values.
 */

export const REJECTION = {
    UnknownAdmission: 'unknown_admission',
    InvalidSignature: 'invalid_signature',
    TokenExpired: 'token_expired',
    NonceSuperseded: 'nonce_superseded',
    AdmissionNotValid: 'admission_not_valid',
    OutsideEventDay: 'outside_event_day',
    NotValidOnThisDay: 'not_valid_on_this_day',
    ReentryNotPermitted: 'reentry_not_permitted',
    WrongEvent: 'wrong_event',
} as const;

export type RejectionReason = (typeof REJECTION)[keyof typeof REJECTION];

export type ReentryPolicy = 'unlimited' | 'once_only' | 'once_per_day';

export type EventDay = {
    day_id: string;
    date: string;
    sequence: number;
    label: string | null;
};

export type LocalState = {
    eventId: string;
    keys: SigningKey[];
    days: EventDay[];
    reentryPolicy: ReentryPolicy;
    /** Admission ULIDs the feed says are revoked. */
    revoked: Set<string>;
    /** Admission ULIDs the feed says are already checked in, plus local accepts. */
    checkedIn: Set<string>;
    /**
     * Admission ULIDs of the event's crew tickets (D-CRW-01). A crew member has
     * entry to the event, not to its programme days, so these are not held to
     * the day calendar. Absent from a server older than #661: nobody is crew.
     */
    crewAdmissions?: ReadonlySet<string>;
};

export type Decision =
    | { accepted: true; admissionId: string; dayId: string | null }
    | {
          accepted: false;
          admissionId: string | null;
          dayId: string | null;
          reason: RejectionReason;
      };

/**
 * The event day covering a moment, compared as plain `YYYY-MM-DD` in the
 * event's own local frame. ADR-0027 keeps event time as wall-clock local plus
 * a timezone, so converting through UTC here would reintroduce exactly the
 * drift that ADR avoids — and a scanner's own clock is the only clock a door
 * has when the uplink is down.
 */
export function dayCovering(days: EventDay[], at: Date): EventDay | null {
    const stamp = [
        at.getFullYear(),
        String(at.getMonth() + 1).padStart(2, '0'),
        String(at.getDate()).padStart(2, '0'),
    ].join('-');

    return days.find((day) => day.date === stamp) ?? null;
}

/** The event day a moment falls on, from the device clock; null outside every day. */
export function dayIdAt(days: EventDay[], at: Date): string | null {
    return dayCovering(days, at)?.day_id ?? null;
}

export function admitsAgain(
    policy: ReentryPolicy,
    alreadyCheckedIn: boolean,
): boolean {
    // `once_per_day` is enforced against the *day-scoped* checked-in set the
    // caller supplies, so both bounded policies reduce to the same question
    // here — which keeps this in step with the server, where the day id is
    // part of the lookup rather than part of the policy branch.
    return policy === 'unlimited' ? true : !alreadyCheckedIn;
}

export function evaluateScan(
    token: string,
    state: LocalState,
    at: Date,
    direction: 'in' | 'out' = 'in',
): Decision {
    const payload = verifyToken(token, state.keys);

    if (payload === null) {
        return {
            accepted: false,
            admissionId: null,
            dayId: null,
            reason: REJECTION.InvalidSignature,
        };
    }

    if (isExpired(payload, Math.floor(at.getTime() / 1000))) {
        return {
            accepted: false,
            admissionId: null,
            dayId: null,
            reason: REJECTION.TokenExpired,
        };
    }

    if (payload.evt !== state.eventId) {
        return {
            accepted: false,
            admissionId: null,
            dayId: null,
            reason: REJECTION.WrongEvent,
        };
    }

    const day = dayCovering(state.days, at);
    const dayId = day?.day_id ?? null;

    // A calendar that exists but has no day for this moment is a rejection: an
    // admission is valid *on a day* (D-ADM-04). An event with no calendar at
    // all is not day-scoped, so it passes — same rule as the server. Crew is
    // exempt, as on the server: they arrive for build-up before the doors open.
    if (
        state.days.length > 0 &&
        dayId === null &&
        !state.crewAdmissions?.has(payload.tid)
    ) {
        return {
            accepted: false,
            admissionId: payload.tid,
            dayId: null,
            reason: REJECTION.OutsideEventDay,
        };
    }

    if (!admitsOnDay(payload, dayId)) {
        return {
            accepted: false,
            admissionId: payload.tid,
            dayId,
            reason: REJECTION.NotValidOnThisDay,
        };
    }

    // The delta's negative facts. A stale feed means these sets are merely
    // older, never absent — the door degrades to signature-only, it never
    // closes (ADR-0033).
    if (state.revoked.has(payload.tid)) {
        return {
            accepted: false,
            admissionId: payload.tid,
            dayId,
            reason: REJECTION.AdmissionNotValid,
        };
    }

    const key =
        state.reentryPolicy === 'once_per_day' && dayId !== null
            ? `${payload.tid}:${dayId}`
            : payload.tid;

    // Re-entry is a rule about coming in. RecordCheckIn skips it for 'out'; the
    // door must agree or a guest inside under once_only could not leave.
    // Crew is exempt from the re-entry rule (D-CRW-01): a crew ticket is entry
    // to the whole event, so a crew member may step out and come back. The door
    // knows who is crew from the delta's `crew_admissions`; a door that has not
    // synced since the person was added behaves as before and applies the rule.
    if (
        direction === 'in' &&
        !state.crewAdmissions?.has(payload.tid) &&
        !admitsAgain(state.reentryPolicy, state.checkedIn.has(key))
    ) {
        return {
            accepted: false,
            admissionId: payload.tid,
            dayId,
            reason: REJECTION.ReentryNotPermitted,
        };
    }

    return { accepted: true, admissionId: payload.tid, dayId };
}

/**
 * The key under which an accepted entry is remembered locally, matching the
 * lookup `evaluateScan` performs.
 */
export function checkedInKey(
    admissionId: string,
    policy: ReentryPolicy,
    dayId: string | null,
): string {
    return policy === 'once_per_day' && dayId !== null
        ? `${admissionId}:${dayId}`
        : admissionId;
}

/**
 * Applies one presence entry of the delta to the checked-in set. `checked_in`
 * adds; `check_in_cancelled` (D-ENT-06) removes the admission's plain key and
 * every day-scoped key (`id:day`). Entries are applied in `sequence` order, so
 * a `checked_in` that follows a cancellation puts the admission back.
 */
export function applyPresenceEntry(
    checkedIn: Set<string>,
    entry: { admission_id: string; kind: string },
): void {
    if (entry.kind === 'checked_in') {
        checkedIn.add(entry.admission_id);

        return;
    }

    if (entry.kind === 'check_in_cancelled') {
        for (const key of [...checkedIn]) {
            if (
                key === entry.admission_id ||
                key.startsWith(`${entry.admission_id}:`)
            ) {
                checkedIn.delete(key);
            }
        }
    }
}

export function rememberLocalAccept(
    checkedIn: Set<string>,
    admissionId: string,
    policy: ReentryPolicy,
    dayId: string | null,
): void {
    checkedIn.add(checkedInKey(admissionId, policy, dayId));
}

/** Undo of this device's own accept: forget exactly the key the accept remembered. */
export function forgetLocalAccept(
    checkedIn: Set<string>,
    admissionId: string,
    policy: ReentryPolicy,
    dayId: string | null,
): void {
    checkedIn.delete(checkedInKey(admissionId, policy, dayId));
}
