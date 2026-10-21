import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const { historyRowLabel, withdrawalReasonLabel } = await import('./labels');

/**
 * A match history row's head as the match page prints it: the kind, then
 * the team it is about. A team's confirm of a game-server result names the
 * team as the one who confirmed (spec A8, fix round 1 M3), so the row never
 * reads as if the result were confirmed while only one side has.
 */
describe('historyRowLabel', () => {
    it('names the team that confirmed a game-server result', () => {
        expect(historyRowLabel('server_result_confirmed', 'Team Rot')).toBe(
            'Team Rot confirmed the game server result.',
        );
    });

    it('words the desk confirming a game-server result without a team', () => {
        expect(historyRowLabel('server_result_confirmed', null)).toBe(
            'Game server result confirmed',
        );
    });

    it('keeps every other kind as its label followed by the team', () => {
        expect(historyRowLabel('reported', 'Team Rot')).toBe(
            'Result reported · Team Rot',
        );
        expect(historyRowLabel('recorded', null)).toBe('Result recorded');
    });
});

/**
 * Why a team left the field, as the console's entrant list prints it. The
 * system's own reason (D-CMP-39) reads as what happened to the ticket, and a
 * reason the list does not know yet falls back to its key.
 */
describe('withdrawalReasonLabel', () => {
    it('words a lost ticket', () => {
        expect(withdrawalReasonLabel('ticket_lost')).toBe(
            'withdrawn because the ticket is no longer valid',
        );
    });

    it('falls back to the key of an unknown reason', () => {
        expect(withdrawalReasonLabel('something_new')).toBe('something_new');
    });
});
