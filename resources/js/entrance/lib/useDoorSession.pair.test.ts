import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { crewTag } from './nameTag';
import { useDoorLists } from './useDoorLists';
import { useDoorSession } from './useDoorSession';

vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    wipeAll: vi.fn(async () => undefined),
    setDeviceToken: vi.fn(async () => undefined),
    allDeltaEntries: vi.fn(async () => []),
    getState: vi.fn(async () => undefined),
    putState: vi.fn(async () => 'k'),
    deleteState: vi.fn(async () => undefined),
}));

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('useDoorSession pair() over a paired tablet', () => {
    it('forgets the old name tag and lists, so the name-tag screen is required again', async () => {
        vi.stubGlobal('window', {
            location: { hash: '', pathname: '/', search: '' },
            history: { replaceState: vi.fn() },
        });
        const scope = effectScope();
        const session = scope.run(() =>
            useDoorSession({
                getDeviceToken: async () => 'new-token',
                origin: () => 'http://localhost',
            }),
        )!;
        const lists = scope.run(() => useDoorLists(session))!;
        const kim = { user_id: 'u-kim', display_name: 'Kim Kraft' };

        session.deviceToken.value = 'old-token';
        session.eventId.value = 'evt';
        session.checkedIn.value = new Set(['a1']);
        session.revoked.value = new Set(['a2']);
        session.revokedNotice.value = true;
        lists.crew.value = [kim];
        lists.eventChecks.value = [
            { key: 'wb', label: 'Wristband', scope: 'first_entry' },
        ];
        lists.feedEntered.value = new Set(['a1']);
        lists.nameTag.value = crewTag(kim);

        vi.spyOn(console, 'error').mockImplementation(() => {});
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new Error('offline');
            }),
        );
        await session.pair('new-token');

        expect(lists.nameTag.value).toBeNull();
        expect(lists.crew.value).toEqual([]);
        expect(lists.eventChecks.value).toEqual([]);
        expect(lists.feedEntered.value.size).toBe(0);
        expect(session.checkedIn.value.size).toBe(0);
        expect(session.revoked.value.size).toBe(0);
        expect(session.eventId.value).toBe('');
        expect(session.revokedNotice.value).toBe(false);
        expect(session.deviceToken.value).toBe('new-token');

        scope.stop();
    });
});
