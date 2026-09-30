import { describe, expect, it, vi } from 'vitest';

vi.mock('./i18n', () => ({
    t: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.split(`:${name}`).join(value),
            key,
        ),
}));

// Vite ?raw: the PHP enum source as text, so the test needs no node types.
import enumSource from '../../../../app-modules/admission/src/Enums/CheckInRejectionReason.php?raw';
import { REJECTION } from './evaluate';
import {
    buildVerdict,
    oversizedVerdict,
    reasonSentence,
    unrecordedVerdict,
} from './verdict';

const admitted = {
    accepted: true as const,
    admissionId: '01j9x3k5m7p9q2r4s6ab12cd34',
    dayId: null,
};
const base = { ticketType: null, clientScanId: 'scan-1' };

describe('buildVerdict', () => {
    it('is green EINLASS for an accepted entry with nothing owed', () => {
        expect(
            buildVerdict({
                ...base,
                decision: admitted,
                direction: 'in',
                checks: [],
            }),
        ).toMatchObject({
            kind: 'green',
            word: 'ADMIT',
            reference: 'AB12-CD34',
            reason: null,
        });
    });

    it('is green AUSGANG for an accepted exit', () => {
        expect(
            buildVerdict({
                ...base,
                decision: admitted,
                direction: 'out',
                checks: [],
            }),
        ).toMatchObject({ kind: 'green', word: 'EXIT' });
    });

    it('is yellow PRÜFEN when an entry owes document checks', () => {
        const checks = [
            {
                key: 'k1',
                label: 'Student ID',
                hint: null,
                source: 'type' as const,
            },
        ];

        expect(
            buildVerdict({
                ...base,
                decision: admitted,
                direction: 'in',
                checks,
            }),
        ).toMatchObject({ kind: 'yellow', word: 'CHECK', checks });
    });

    it('owes no document checks on the way out', () => {
        const checks = [
            {
                key: 'k1',
                label: 'Student ID',
                hint: null,
                source: 'type' as const,
            },
        ];

        expect(
            buildVerdict({
                ...base,
                decision: admitted,
                direction: 'out',
                checks,
            }).kind,
        ).toBe('green');
    });

    it('is red KEIN EINLASS with the reason sentence, and still names only the reference', () => {
        const verdict = buildVerdict({
            ...base,
            decision: {
                accepted: false,
                admissionId: '01j9x3k5m7p9q2r4s6ab12cd34',
                dayId: null,
                reason: REJECTION.AdmissionNotValid,
            },
            direction: 'in',
            checks: [],
        });

        expect(verdict).toMatchObject({
            kind: 'red',
            word: 'NO ENTRY',
            reference: 'AB12-CD34',
        });
        expect(verdict.reason).toBe(
            'This ticket is not valid: it has been revoked or is outside its validity period.',
        );
    });

    it('has no reference for a forged token', () => {
        const verdict = buildVerdict({
            ...base,
            decision: {
                accepted: false,
                admissionId: null,
                dayId: null,
                reason: REJECTION.InvalidSignature,
            },
            direction: 'in',
            checks: [],
        });

        expect(verdict.reference).toBeNull();
    });
});

describe('reasonSentence', () => {
    it.each([
        [
            'cancel_too_late',
            'Undo refused: the undo came too late, the guest stays checked in.',
        ],
        [
            'cancel_other_device',
            'Undo refused: the check-in was made on another device, the guest stays checked in.',
        ],
        [
            'cancel_not_found',
            'Undo refused: the server does not know this scan, the guest stays as recorded.',
        ],
        [
            'cancel_not_accepted',
            'Undo refused: only an accepted check-in can be undone.',
        ],
        [
            'cancel_already_cancelled',
            'Undo refused: this check-in was already undone.',
        ],
    ])('explains the refused undo %s', (code, sentence) => {
        expect(reasonSentence(code)).toBe(sentence);
    });

    it('keeps the console wording and falls back to the code for an unknown one', () => {
        expect(reasonSentence(REJECTION.WrongEvent)).toBe(
            'This ticket belongs to a different event.',
        );
        expect(reasonSentence('something_new')).toBe('something_new');
        expect(reasonSentence(null)).toBe('');
    });

    it('words the outside-event-day refusal for the direction of the scan', () => {
        expect(reasonSentence(REJECTION.OutsideEventDay, 'out')).toBe(
            'There is no event day today, so nobody can be checked out right now.',
        );
        expect(reasonSentence(REJECTION.OutsideEventDay)).toBe(
            'There is no event day today, so nobody can be checked in right now.',
        );
    });

    it('has a sentence for every reason the door or the server can produce', () => {
        // The server's reasons are the backing values of the PHP enum; read
        // them from the source so a new case cannot reach staff as a raw code.
        const serverCodes = [
            ...enumSource.matchAll(/case \w+ = '(\w+)';/g),
        ].map((match) => match[1]);

        expect(serverCodes.length).toBeGreaterThanOrEqual(9);

        for (const code of [...serverCodes, ...Object.values(REJECTION)]) {
            expect(reasonSentence(code), code).not.toBe(code);
        }
    });
});

describe('unrecordedVerdict', () => {
    it('is a red verdict with the scan-again reason and no reference', () => {
        expect(unrecordedVerdict('in', 'scan-1')).toMatchObject({
            kind: 'red',
            reason: 'Scan not recorded — scan again',
            reference: null,
            clientScanId: 'scan-1',
        });
    });
});

describe('oversizedVerdict', () => {
    it('is a red verdict with the existing invalid-code reason and no reference', () => {
        expect(oversizedVerdict('in', 'scan-2')).toMatchObject({
            kind: 'red',
            direction: 'in',
            reason: 'The ticket code could not be verified.',
            reference: null,
            checks: [],
            clientScanId: 'scan-2',
        });
    });
});
