import type { OwedCheck } from './checks';
import { REJECTION } from './evaluate';
import type { Decision } from './evaluate';
import { t } from './i18n';
import { ticketReference } from './token';

/**
 * What the door shows for one scan. Never a name (ADR-0033): the only
 * identity is the ticket reference. `ticketType` is null for scans (the token
 * and delta carry ids only) and is filled by search results.
 */
export type Verdict = {
    kind: 'green' | 'yellow' | 'red';
    direction: 'in' | 'out';
    word: string;
    reason: string | null;
    reference: string | null;
    ticketType: string | null;
    /** What to hand the guest after an accepted check-in (#759, D-BDG-24); absent when the door has no table. */
    handout?: string | null;
    checks: OwedCheck[];
    clientScanId: string;
};

/**
 * The refusal as a sentence staff can read out. The same words the console
 * uses for the same reason code (`CheckInRejectionReason::consoleSentence()`),
 * so the two surfaces share one translation. Server reason codes arrive as
 * plain strings; an unknown one is shown as the code itself.
 */
export function reasonSentence(
    code: string | null,
    direction: 'in' | 'out' = 'in',
): string {
    if (code === null) {
        return '';
    }

    const sentences: Record<string, string> = {
        [REJECTION.UnknownAdmission]: t('This ticket does not exist.'),
        [REJECTION.InvalidSignature]: t(
            'The ticket code could not be verified.',
        ),
        [REJECTION.TokenExpired]: t('The ticket code has expired.'),
        [REJECTION.NonceSuperseded]: t(
            'This ticket code has been replaced by a newer one.',
        ),
        [REJECTION.AdmissionNotValid]: t(
            'This ticket is not valid: it has been revoked or is outside its validity period.',
        ),
        [REJECTION.OutsideEventDay]:
            direction === 'out'
                ? t(
                      'There is no event day today, so nobody can be checked out right now.',
                  )
                : t(
                      'There is no event day today, so nobody can be checked in right now.',
                  ),
        [REJECTION.NotValidOnThisDay]: t(
            'This ticket is not valid on this event day.',
        ),
        [REJECTION.ReentryNotPermitted]: t(
            'This event does not permit re-entry, and this ticket has already been used to enter.',
        ),
        [REJECTION.WrongEvent]: t('This ticket belongs to a different event.'),
        cancel_too_late: t(
            'Undo refused: the undo came too late, the guest stays checked in.',
        ),
        cancel_other_device: t(
            'Undo refused: the check-in was made on another device, the guest stays checked in.',
        ),
        cancel_not_found: t(
            'Undo refused: the server does not know this scan, the guest stays as recorded.',
        ),
        cancel_not_accepted: t(
            'Undo refused: only an accepted check-in can be undone.',
        ),
        cancel_already_cancelled: t(
            'Undo refused: this check-in was already undone.',
        ),
    };

    return sentences[code] ?? code;
}

export function buildVerdict(input: {
    decision: Decision;
    direction: 'in' | 'out';
    checks: OwedCheck[];
    ticketType: string | null;
    handout?: string | null;
    clientScanId: string;
}): Verdict {
    const { decision, direction } = input;
    const reference =
        decision.admissionId === null
            ? null
            : ticketReference(decision.admissionId);
    const common = {
        direction,
        reference,
        ticketType: input.ticketType,
        // Only a way in that was accepted hands anything out.
        handout:
            decision.accepted && direction === 'in'
                ? (input.handout ?? null)
                : null,
        clientScanId: input.clientScanId,
    };

    if (!decision.accepted) {
        return {
            ...common,
            kind: 'red',
            word: t('NO ENTRY'),
            reason: reasonSentence(decision.reason, direction),
            checks: [],
        };
    }

    const owed = direction === 'in' ? input.checks : [];

    if (owed.length > 0) {
        return {
            ...common,
            kind: 'yellow',
            word: t('CHECK'),
            reason: null,
            checks: owed,
        };
    }

    return {
        ...common,
        kind: 'green',
        word: direction === 'in' ? t('ADMIT') : t('EXIT'),
        reason: null,
        checks: [],
    };
}

/**
 * The red answer for a scan the device could not store. Nothing was recorded
 * (and nothing admitted): the guest has to scan again.
 */
export function unrecordedVerdict(
    direction: 'in' | 'out',
    clientScanId: string,
): Verdict {
    return {
        kind: 'red',
        direction,
        word: t('NO ENTRY'),
        reason: t('Scan not recorded — scan again'),
        reference: null,
        ticketType: null,
        checks: [],
        clientScanId,
    };
}

/**
 * The red answer for a code too long to be a ticket (see `MAX_CODE_LENGTH`).
 * It is never enqueued; the reason is the ordinary invalid-signature one.
 */
export function oversizedVerdict(
    direction: 'in' | 'out',
    clientScanId: string,
): Verdict {
    return {
        kind: 'red',
        direction,
        word: t('NO ENTRY'),
        reason: reasonSentence(REJECTION.InvalidSignature, direction),
        reference: null,
        ticketType: null,
        checks: [],
        clientScanId,
    };
}

/**
 * The red answer for a pickup QR (`KVXP1.`, ADR-0087 point 6) scanned at a
 * device that is not a pickup point. It is not a ticket, so it is never
 * enqueued, never stored and never sent as a scan: the guest is told where
 * their goods are handed over instead.
 */
export function pickupElsewhereVerdict(
    direction: 'in' | 'out',
    clientScanId: string,
): Verdict {
    return {
        kind: 'red',
        direction,
        word: t('PICKUP CODE'),
        reason: t(
            'This is a pickup code, not a ticket. Pre-ordered goods are handed over at the pickup point.',
        ),
        reference: null,
        ticketType: null,
        checks: [],
        clientScanId,
    };
}
