import { describe, expect, it, vi } from 'vitest';
import {
    announcementOf,
    muteSentence,
    noticeSentence,
    secondsUntil,
} from './liveState';

// The real `trans()` boots laravel-vue-i18n against `document`, which these
// node-environment files only stub: the key with its replacements is enough,
// and `transChoice` picks the "{1}" or the "[2,*]" half by hand.
vi.mock('laravel-vue-i18n', () => {
    const fill = (text: string, replace: Record<string, unknown> = {}) =>
        Object.entries(replace).reduce(
            (result, [name, value]) =>
                result.replace(`:${name}`, String(value)),
            text,
        );

    return {
        trans: fill,
        transChoice: (key: string, count: number) =>
            fill(
                (key.split('|')[count === 1 ? 0 : 1] ?? key).replace(
                    /^(\{\d+\}|\[[^\]]*\])\s*/,
                    '',
                ),
                { count },
            ),
    };
});

describe('noticeSentence', () => {
    it('names the refusal in force and nothing for an open room', () => {
        expect(noticeSentence('room_locked')).toContain('locked');
        expect(noticeSentence('room_closed')).toContain('closed');
        expect(noticeSentence('read_only')).toContain('read-only');
        expect(noticeSentence(null)).toBeNull();
    });
});

describe('secondsUntil', () => {
    const now = Date.parse('2026-10-18T20:00:00Z');

    it('is null for an indefinite mute', () => {
        expect(secondsUntil(null, now)).toBeNull();
    });

    it('rounds up and never reports less than a second', () => {
        expect(secondsUntil('2026-10-18T20:00:30Z', now)).toBe(30);
        expect(secondsUntil('2026-10-18T20:00:00.400Z', now)).toBe(1);
        expect(secondsUntil('2026-10-18T19:59:00Z', now)).toBe(1);
    });
});

describe('muteSentence', () => {
    it('carries the reason for a timed and for an indefinite mute', () => {
        expect(muteSentence('Spam', null)).toContain('Spam');
        expect(muteSentence('Spam', 30)).toContain('Spam');
        expect(muteSentence('Spam', 600)).toContain('Spam');
    });
});

describe('announcementOf', () => {
    const line = {
        id: '01',
        roomId: 'r',
        authorUserId: 'u2',
        authorUsername: 'ada',
        body: 'Hallo',
        postedAt: '2026-10-18T20:00:00Z',
    } as Konventix.Community.Data.ShoutboxLineData;

    it('reads another person\'s line as "@handle: text"', () => {
        expect(announcementOf(line, 'u1')).toBe('@ada: Hallo');
    });

    it('reads nobody known as a neutral placeholder, never a name', () => {
        expect(announcementOf({ ...line, authorUsername: null }, 'u1')).toBe(
            'Participant: Hallo',
        );
    });

    it('reads a game line by handle, or by the in-game name of an unlinked player', () => {
        expect(announcementOf({ ...line, source: 'game' }, 'u1')).toBe(
            '@ada said in the game: Hallo',
        );
        expect(
            announcementOf(
                {
                    ...line,
                    authorUserId: null,
                    authorUsername: null,
                    authorLabel: 'xX_Sniper_Xx',
                    source: 'game',
                },
                'u1',
            ),
        ).toBe('xX_Sniper_Xx said in the game: Hallo');
    });

    it('does not read the viewer their own line, or a line without a body', () => {
        expect(announcementOf(line, 'u2')).toBeNull();
        expect(announcementOf({ ...line, body: null }, 'u1')).toBeNull();
    });
});
