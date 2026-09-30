import { describe, expect, it } from 'vitest';
import {
    isSearchable,
    latestWins,
    matchHistory,
    normalizeReference,
    verdictInput,
    verdictToDecision,
} from './search';

import type { ScanHistoryEntry } from './store';

function entry(over: Partial<ScanHistoryEntry>): ScanHistoryEntry {
    return {
        client_scan_id: crypto.randomUUID(),
        admission_id: '01ADMISSIONAAAAAAAAAAAAAAA',
        ticket_reference: 'AB12-CD34',
        token: 'KVX1.token.sig',
        direction: 'in',
        scanned_at: '2026-10-16T18:00:00.000Z',
        accepted: true,
        synced: true,
        ...over,
    };
}

describe('normalizeReference', () => {
    it.each([
        ['AB12-CD34', 'AB12CD34'],
        ['ab12-cd34', 'AB12CD34'],
        ['ab12cd34', 'AB12CD34'],
        ['ab12 cd34', 'AB12CD34'],
        ['  ab12   cd34  ', 'AB12CD34'],
    ])('reads %s as %s', (typed, expected) => {
        expect(normalizeReference(typed)).toBe(expected);
    });
});

describe('isSearchable', () => {
    it('needs three characters once separators and the handle sigil are gone', () => {
        expect(isSearchable('ab')).toBe(false);
        expect(isSearchable('  ab  ')).toBe(false);
        expect(isSearchable('@ab')).toBe(false);
        expect(isSearchable('- -')).toBe(false);
        expect(isSearchable('abc')).toBe(true);
        expect(isSearchable('ab 1')).toBe(true);
        expect(isSearchable('@abc')).toBe(true);
    });
});

describe('matchHistory', () => {
    const history = [
        entry({
            admission_id: 'A',
            ticket_reference: 'AB12-CD34',
            scanned_at: '2026-10-16T18:00:00.000Z',
        }),
        entry({
            admission_id: 'B',
            ticket_reference: 'ZZ99-YY88',
            scanned_at: '2026-10-16T19:00:00.000Z',
        }),
    ];

    it.each([
        'AB12-CD34',
        'ab12-cd34',
        'ab12cd34',
        'ab12 cd34',
        'cd34',
        'B12 CD',
    ])('finds a reference typed as %s', (typed) => {
        const hits = matchHistory(history, typed);

        expect(hits.map((h) => h.admissionId)).toEqual(['A']);
        expect(hits[0].ticketReference).toBe('AB12-CD34');
        expect(hits[0].token).toBe('KVX1.token.sig');
    });

    it('finds nothing for a short or unknown query', () => {
        expect(matchHistory(history, 'ab')).toEqual([]);
        expect(matchHistory(history, 'nomatch')).toEqual([]);
    });

    it('keeps the newest scan per admission and orders newest first', () => {
        const scans = [
            entry({
                admission_id: 'A',
                ticket_reference: 'AB12-CD34',
                scanned_at: '2026-10-16T18:00:00.000Z',
                direction: 'in',
            }),
            entry({
                admission_id: 'A',
                ticket_reference: 'AB12-CD34',
                scanned_at: '2026-10-16T20:00:00.000Z',
                direction: 'out',
            }),
            entry({
                admission_id: 'C',
                ticket_reference: 'AB12-EF56',
                scanned_at: '2026-10-16T19:00:00.000Z',
            }),
        ];

        const hits = matchHistory(scans, 'ab12');

        expect(hits.map((h) => [h.admissionId, h.lastDirection])).toEqual([
            ['A', 'out'],
            ['C', 'in'],
        ]);
    });

    it('matches a reference only from four characters, like the server (three would hit random ids)', () => {
        expect(matchHistory(history, 'cd3')).toEqual([]);
        expect(matchHistory(history, '@cd3')).toEqual([]);
    });

    it('skips entries without a token: a guest checked in by name cannot be re-evaluated', () => {
        expect(matchHistory([entry({ token: '' })], 'ab12cd34')).toEqual([]);
    });

    it('returns at most the limit', () => {
        const many = Array.from({ length: 15 }, (_, n) =>
            entry({
                admission_id: `ID${n}`,
                ticket_reference: `AB12-${String(1000 + n)}`,
            }),
        );

        expect(matchHistory(many, 'ab12', 10)).toHaveLength(10);
    });
});

describe('verdictToDecision', () => {
    const base = {
        clientScanId: 's1',
        direction: 'in' as const,
        admissionId: '01ADM',
        ticketReference: 'AB12-CD34',
        typeLabel: 'Weekend pass',
        dayId: '01DAY',
        duplicate: false,
    };

    it('maps an accepted verdict', () => {
        expect(
            verdictToDecision({
                ...base,
                result: 'accepted',
                reasonCode: null,
            }),
        ).toEqual({
            accepted: true,
            admissionId: '01ADM',
            dayId: '01DAY',
        });
    });

    it('maps a rejected verdict to the same reason code the offline evaluation would give', () => {
        expect(
            verdictToDecision({
                ...base,
                result: 'rejected',
                reasonCode: 'admission_not_valid',
                dayId: null,
            }),
        ).toEqual({
            accepted: false,
            admissionId: '01ADM',
            dayId: null,
            reason: 'admission_not_valid',
        });
    });
});

describe('verdictInput', () => {
    it('is buildVerdict input: no checks (already answered in the sheet), the type label as ticket type', () => {
        const input = verdictInput({
            clientScanId: 's1',
            result: 'accepted',
            reasonCode: null,
            direction: 'out',
            admissionId: '01ADM',
            ticketReference: 'AB12-CD34',
            typeLabel: 'Weekend pass',
            dayId: '01DAY',
            duplicate: false,
        });

        expect(input).toEqual({
            decision: { accepted: true, admissionId: '01ADM', dayId: '01DAY' },
            direction: 'out',
            checks: [],
            ticketType: 'Weekend pass',
            clientScanId: 's1',
        });
    });
});

describe('latestWins', () => {
    it('lets only the most recent begin() count as current', () => {
        const guard = latestWins();

        const first = guard.begin();
        expect(first()).toBe(true);

        const second = guard.begin();
        expect(first()).toBe(false);
        expect(second()).toBe(true);
    });
});
