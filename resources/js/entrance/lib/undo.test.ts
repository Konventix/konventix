import { describe, expect, it } from 'vitest';
import type { ScanHistoryEntry } from './store';
import { UNDO_WINDOW_MS, formatCountdown, undoCandidate } from './undo';

function entry(overrides: Partial<ScanHistoryEntry>): ScanHistoryEntry {
    return {
        client_scan_id: 's1',
        admission_id: '01ADMISSION0000000000AB12CD34',
        ticket_reference: 'AB12-CD34',
        token: 'KVX1.x',
        direction: 'in',
        scanned_at: '2026-10-16T10:00:00.000Z',
        accepted: true,
        synced: false,
        ...overrides,
    };
}

const at = (iso: string) => new Date(iso);

describe('undoCandidate', () => {
    it('offers the newest accepted check-in with its remaining time', () => {
        // Derivation: 5 min window - 1 min elapsed = 4 min.
        expect(
            undoCandidate([entry({})], at('2026-10-16T10:01:00.000Z')),
        ).toEqual({
            client_scan_id: 's1',
            ticket_reference: 'AB12-CD34',
            remaining_ms: 4 * 60_000,
        });
    });

    it('stops offering at five minutes', () => {
        expect(
            undoCandidate([entry({})], at('2026-10-16T10:04:59.999Z')),
        ).not.toBeNull();
        expect(
            undoCandidate(
                [entry({})],
                new Date(
                    Date.parse('2026-10-16T10:00:00.000Z') + UNDO_WINDOW_MS,
                ),
            ),
        ).toBeNull();
    });

    it('offers only the newest accepted entry, never an older one', () => {
        const history = [
            entry({
                client_scan_id: 'old',
                scanned_at: '2026-10-16T10:00:00.000Z',
            }),
            entry({
                client_scan_id: 'new',
                scanned_at: '2026-10-16T10:02:00.000Z',
                ticket_reference: 'ZZ99-ZZ99',
            }),
        ];

        expect(
            undoCandidate(history, at('2026-10-16T10:03:00.000Z'))
                ?.client_scan_id,
        ).toBe('new');
    });

    it('offers nothing once the newest accepted entry is undone, and does not fall back', () => {
        const history = [
            entry({
                client_scan_id: 'old',
                scanned_at: '2026-10-16T10:00:00.000Z',
            }),
            entry({
                client_scan_id: 'new',
                scanned_at: '2026-10-16T10:02:00.000Z',
                cancelled: true,
            }),
        ];

        expect(
            undoCandidate(history, at('2026-10-16T10:03:00.000Z')),
        ).toBeNull();
    });

    it('never offers a check-out or a refused scan', () => {
        const refused = entry({
            client_scan_id: 'r',
            accepted: false,
            scanned_at: '2026-10-16T10:02:00.000Z',
        });

        expect(
            undoCandidate(
                [entry({ direction: 'out' })],
                at('2026-10-16T10:01:00.000Z'),
            ),
        ).toBeNull();
        // The refused scan is newer but not accepted, so the accepted check-in before it is still the candidate.
        expect(
            undoCandidate([entry({}), refused], at('2026-10-16T10:03:00.000Z'))
                ?.client_scan_id,
        ).toBe('s1');
    });

    it('offers nothing for an empty history', () => {
        expect(undoCandidate([], at('2026-10-16T10:00:00.000Z'))).toBeNull();
    });
});

describe('formatCountdown', () => {
    it.each([
        [UNDO_WINDOW_MS, '5:00'],
        [UNDO_WINDOW_MS + 900, '5:00'], // stale tick: clamped, never 5:01
        [4 * 60_000 + 1, '4:01'], // rounds up: 240.001 s -> 241 s
        [61_000, '1:01'],
        [1, '0:01'],
        [0, '0:00'],
        [-500, '0:00'],
    ])('shows %i ms as %s', (ms, text) => {
        expect(formatCountdown(ms)).toBe(text);
    });
});
