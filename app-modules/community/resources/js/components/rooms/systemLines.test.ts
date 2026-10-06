import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => `<${value}>`,
}));

const { systemLineText } = await import('./systemLines');

/**
 * The closed catalogue the match timeline's system lines are rendered from
 * (spec A3.3/A6): side positions become the side names the page already
 * shows, never anything the server would have had to send. Every
 * `MatchHistoryKind` has its sentence; a kind this client does not know yet
 * still reads as one.
 */
describe('systemLineText', () => {
    const names = { '1': 'Team Rot', '2': 'Team Blau' };

    it('names the side and the score of a report', () => {
        expect(
            systemLineText(
                'reported',
                { side: 2, scores: { '1': 1, '2': 2 } },
                names,
            ),
        ).toBe('Team Blau reported 1:2.');
    });

    it('reads a score line the server sent as a list', () => {
        expect(
            systemLineText('reported', { side: 1, scores: [3, 0] }, names),
        ).toBe('Team Rot reported 3:0.');
    });

    it('falls back to the side number when the page has no names', () => {
        expect(systemLineText('confirmed', { side: 1 }, {})).toBe(
            'Side 1 confirmed the result.',
        );
    });

    it('says "a side" when the line names no side at all', () => {
        expect(systemLineText('confirmed', {}, names)).toBe(
            'A side confirmed the result.',
        );
    });

    it('renders a recorded result with its winner', () => {
        expect(
            systemLineText(
                'recorded',
                { scores: { '1': 2, '2': 1 }, winnerSide: 1 },
                names,
            ),
        ).toBe('Result recorded: 2:1, Team Rot wins.');
    });

    it('renders a recorded draw and a recorded result without a score', () => {
        expect(
            systemLineText('recorded', { scores: { '1': 1, '2': 1 } }, names),
        ).toBe('Result recorded: 1:1.');
        expect(systemLineText('recorded', { winnerSide: 2 }, names)).toBe(
            'Result recorded: Team Blau wins.',
        );
        expect(systemLineText('recorded', {}, names)).toBe(
            'The result was recorded.',
        );
    });

    it('says a dispute goes to the organisers', () => {
        expect(systemLineText('disputed', { side: 1 }, names)).toBe(
            'Team Rot disputed the result. The organisers decide.',
        );
    });

    it('words a resolved dispute with and without its outcome', () => {
        expect(
            systemLineText(
                'resolved',
                { scores: { '1': 0, '2': 2 }, winnerSide: 2 },
                names,
            ),
        ).toBe('The organisers decided the dispute: 0:2, Team Blau wins.');
        expect(systemLineText('resolved', { winnerSide: 1 }, names)).toBe(
            'The organisers decided the dispute: Team Rot wins.',
        );
        expect(systemLineText('resolved', {}, names)).toBe(
            'The organisers decided the dispute.',
        );
    });

    it('words a correction with the previous winner, and without it when it is absent', () => {
        expect(
            systemLineText(
                'corrected',
                { winnerSide: 2, previousWinnerSide: 1 },
                names,
            ),
        ).toBe(
            'The organisers corrected the result: Team Blau wins instead of Team Rot.',
        );
        expect(systemLineText('corrected', { winnerSide: 2 }, names)).toBe(
            'The organisers corrected the result: Team Blau wins.',
        );
        expect(
            systemLineText(
                'corrected',
                { winnerSide: 1, previousWinnerSide: 1 },
                names,
            ),
        ).toBe('The organisers corrected the result: Team Rot wins.');
        expect(systemLineText('corrected', {}, names)).toBe(
            'The organisers corrected the result.',
        );
    });

    it('words a voided result, with or without a previous winner', () => {
        const text =
            'A correction voided this result; the match is played again.';

        expect(systemLineText('voided_by_correction', {}, names)).toBe(text);
        expect(
            systemLineText(
                'voided_by_correction',
                { previousWinnerSide: 2 },
                names,
            ),
        ).toBe(text);
    });

    it('words a schedule with its time, and without one', () => {
        expect(
            systemLineText(
                'scheduled',
                { scheduledAt: '2026-10-10T14:00:00+00:00' },
                names,
            ),
        ).toBe('The match is scheduled for <2026-10-10T14:00:00+00:00>.');
        expect(systemLineText('scheduled', {}, names)).toBe(
            'The match was scheduled.',
        );
        expect(
            systemLineText(
                'rescheduled',
                {
                    scheduledAt: '2026-10-10T15:00:00+00:00',
                    previousScheduledAt: '2026-10-10T14:00:00+00:00',
                },
                names,
            ),
        ).toBe('The match was moved to <2026-10-10T15:00:00+00:00>.');
        expect(systemLineText('rescheduled', {}, names)).toBe(
            'The match was rescheduled.',
        );
    });

    it.each([
        ['started', {}, 'The match has started.'],
        ['checked_in', { side: 2 }, 'Team Blau checked in.'],
        ['reported', { side: 1 }, 'Team Rot reported a result.'],
        ['cancelled', {}, 'The match was cancelled.'],
        ['session_live', {}, 'The game server is live.'],
        ['session_failed', {}, 'The game server reported a problem.'],
    ] as const)('words %s', (kind, params, expected) => {
        expect(systemLineText(kind, { ...params }, names)).toBe(expected);
    });

    it('has a sentence for every timeline kind the server knows today', () => {
        const kinds = [
            'scheduled',
            'rescheduled',
            'started',
            'checked_in',
            'reported',
            'confirmed',
            'disputed',
            'resolved',
            'recorded',
            'corrected',
            'voided_by_correction',
            'cancelled',
            'session_live',
            'session_failed',
            'server_result_pending',
            'server_result_confirmed',
            'server_result_escalated',
            'server_result_rejected',
            'session_result',
        ];

        for (const kind of kinds) {
            expect(systemLineText(kind, {}, names), kind).not.toBe(
                'The match was updated.',
            );
        }
    });

    it('words the game-server result kinds', () => {
        expect(systemLineText('server_result_pending', {}, {})).toBe(
            'Game server result waiting for confirmation',
        );
        expect(systemLineText('session_result', {}, {})).toBe(
            'Game server result noted',
        );
    });

    it("names the side that confirmed a game-server result, and words the desk's confirm without one", () => {
        expect(
            systemLineText('server_result_confirmed', { side: 2 }, names),
        ).toBe('Team Blau confirmed the game server result.');
        expect(systemLineText('server_result_confirmed', {}, names)).toBe(
            'Game server result confirmed',
        );
    });

    it('has a sentence for a kind it does not know yet', () => {
        expect(systemLineText('a_kind_from_a_newer_server', {}, names)).toBe(
            'The match was updated.',
        );
        expect(systemLineText('', {}, names)).toBe('The match was updated.');
    });
});
