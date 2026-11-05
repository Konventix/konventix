import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { createGeneration } from './generation';
import { crewTag } from './nameTag';
import type { CrewMember } from './nameTag';
import * as store from './store';
import { useDoorLists } from './useDoorLists';
import type { DoorSession } from './useDoorSession';

vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    allDeltaEntries: vi.fn(),
    deleteState: vi.fn(),
    getState: vi.fn(),
    putState: vi.fn(),
}));

const kim: CrewMember = { user_id: 'u-kim', display_name: 'Kim Kraft' };
const wristband = {
    key: 'wb',
    label: 'Wristband',
    scope: 'first_entry' as const,
};

/** A session that only records what the lists register, and runs it on demand. */
function stubSession() {
    const generation = createGeneration();
    const handlers = {
        reset: [] as Array<() => void>,
        hydrate: [] as Array<() => Promise<void>>,
        entry: [] as Array<
            (e: { kind: string; admission_id: string }) => Promise<void>
        >,
        delta: [] as Array<
            (d: unknown, superseded: () => boolean) => Promise<void>
        >,
    };
    const session = {
        generation,
        deviceToken: ref<string | null>('tok'),
        onReset: (fn: () => void) => handlers.reset.push(fn),
        onHydrate: (fn: () => Promise<void>) => handlers.hydrate.push(fn),
        onDeltaEntry: (fn: never) => handlers.entry.push(fn),
        onDelta: (fn: never) => handlers.delta.push(fn),
    };

    return { session: session as unknown as DoorSession, handlers, generation };
}

function storedState(values: Record<string, unknown>) {
    vi.mocked(store.getState).mockImplementation(
        async (key: string) => values[key] as never,
    );
}

beforeEach(() => {
    vi.resetAllMocks();
    vi.mocked(store.allDeltaEntries).mockResolvedValue([]);
    vi.mocked(store.putState).mockResolvedValue('k');
    vi.mocked(store.deleteState).mockResolvedValue(undefined);
});

describe('useDoorLists hydrate', () => {
    it('reads crew, checks, a valid tag and the checked-in feed', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        storedState({
            crew: [kim],
            door_checks: [wristband],
            name_tag: crewTag(kim),
        });
        vi.mocked(store.allDeltaEntries).mockResolvedValue([
            { admission_id: 'a1', kind: 'checked_in' },
            { admission_id: 'a2', kind: 'revoked' },
        ]);

        await handlers.hydrate[0]();

        expect(lists.crew.value).toEqual([kim]);
        expect(lists.crewKnown.value).toBe(true);
        expect(lists.eventChecks.value).toEqual([wristband]);
        expect(lists.nameTag.value).toEqual(crewTag(kim));
        expect([...lists.feedEntered.value]).toEqual(['a1']);
    });

    it('drops an invalid stored tag and reports an unknown crew list', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        storedState({ name_tag: { user_id: '', label: 'Kim' } });

        await handlers.hydrate[0]();

        expect(lists.nameTag.value).toBeNull();
        expect(lists.crewKnown.value).toBe(false);
    });

    it('keeps a long crew tag stored from the list', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        const long = { user_id: 'u-long', label: 'L'.repeat(80) };
        storedState({ name_tag: long });

        await handlers.hydrate[0]();

        expect(lists.nameTag.value).toEqual(long);
    });
});

describe('useDoorLists onDelta', () => {
    it('keeps crew and checks in memory and persists them', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);

        await handlers.delta[0](
            { crew: [kim], door_checks: [wristband] },
            () => false,
        );

        expect(lists.crew.value).toEqual([kim]);
        expect(lists.eventChecks.value).toEqual([wristband]);
        expect(store.putState).toHaveBeenCalledWith('crew', [kim]);
        expect(store.putState).toHaveBeenCalledWith('door_checks', [wristband]);
    });

    it('keeps what is stored when an older server omits both fields', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        lists.crew.value = [kim];

        await handlers.delta[0]({}, () => false);

        expect(lists.crew.value).toEqual([kim]);
        expect(store.putState).not.toHaveBeenCalled();
    });

    it('leaves memory and disk empty when the pass is superseded from the start', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);

        await handlers.delta[0](
            { crew: [kim], door_checks: [wristband] },
            () => true,
        );

        expect(lists.crew.value).toEqual([]);
        expect(lists.eventChecks.value).toEqual([]);
        expect(store.putState).not.toHaveBeenCalled();
    });

    it('does not let door checks in after a wipe that happened during the crew write', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        let wiped = false;
        vi.mocked(store.putState).mockImplementation(async () => {
            wiped = true; // the device is re-paired while the crew write is in flight

            return 'k';
        });

        await handlers.delta[0](
            { crew: [kim], door_checks: [wristband] },
            () => wiped,
        );

        expect(lists.eventChecks.value).toEqual([]);
        expect(store.putState).toHaveBeenCalledTimes(1);
        expect(store.deleteState).toHaveBeenCalledWith('crew');
    });
});

describe('useDoorLists name tag', () => {
    it('persists a confirmed tag and closes the sheet', async () => {
        const { session } = stubSession();
        const lists = useDoorLists(session);
        lists.openNameTag();

        await lists.confirmNameTag(crewTag(kim));

        expect(lists.nameTag.value).toEqual(crewTag(kim));
        expect(lists.nameTagOpen.value).toBe(false);
        expect(store.putState).toHaveBeenCalledWith('name_tag', crewTag(kim));
    });

    it('takes the write back and stays without a tag when the device was re-paired meanwhile', async () => {
        const { session, generation } = stubSession();
        const lists = useDoorLists(session);
        vi.mocked(store.putState).mockImplementation(async () => {
            generation.bump();

            return 'k';
        });

        await lists.confirmNameTag(crewTag(kim));

        expect(lists.nameTag.value).toBeNull();
        expect(store.deleteState).toHaveBeenCalledWith('name_tag');
    });

    it('empties everything on reset', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);

        await handlers.delta[0](
            { crew: [kim], door_checks: [wristband] },
            () => false,
        );
        await lists.confirmNameTag(crewTag(kim));
        handlers.reset[0]();

        expect(lists.crew.value).toEqual([]);
        expect(lists.eventChecks.value).toEqual([]);
        expect(lists.nameTag.value).toBeNull();
        expect(lists.crewKnown.value).toBe(false);
    });
});

describe('useDoorLists saved names (#671)', () => {
    it('reads valid stored names back and drops the rest', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);
        storedState({ saved_names: ['Kim', 7, '', 'kim', 'Adam'] });

        await handlers.hydrate[0]();

        expect(lists.savedNames.value).toEqual(['Kim', 'Adam']);
    });

    it('remembers a free-text name only on a confirm that asks for it', async () => {
        const { session } = stubSession();
        const lists = useDoorLists(session);

        await lists.confirmNameTag({ user_id: null, label: 'Guest' });
        expect(lists.savedNames.value).toEqual([]);
        expect(store.putState).not.toHaveBeenCalledWith(
            'saved_names',
            expect.anything(),
        );

        await lists.confirmNameTag({ user_id: null, label: 'Guest' }, true);
        expect(lists.savedNames.value).toEqual(['Guest']);
        expect(store.putState).toHaveBeenCalledWith('saved_names', ['Guest']);
    });

    it('never remembers a crew tag', async () => {
        const { session } = stubSession();
        const lists = useDoorLists(session);

        await lists.confirmNameTag(crewTag(kim), true);

        expect(lists.savedNames.value).toEqual([]);
    });

    it('forgets one name without touching the current name tag', async () => {
        const { session } = stubSession();
        const lists = useDoorLists(session);

        await lists.confirmNameTag({ user_id: null, label: 'Guest' }, true);
        await lists.confirmNameTag({ user_id: null, label: 'Other' }, true);
        await lists.removeSavedName('guest');

        expect(lists.savedNames.value).toEqual(['Other']);
        expect(lists.nameTag.value).toEqual({ user_id: null, label: 'Other' });
        expect(store.putState).toHaveBeenLastCalledWith('saved_names', [
            'Other',
        ]);
    });

    it('is emptied by a reset', async () => {
        const { session, handlers } = stubSession();
        const lists = useDoorLists(session);

        await lists.confirmNameTag({ user_id: null, label: 'Guest' }, true);
        handlers.reset[0]();

        expect(lists.savedNames.value).toEqual([]);
    });

    it('takes the names back from disk when a wipe overtakes the write', async () => {
        const { session, generation } = stubSession();
        const lists = useDoorLists(session);
        vi.mocked(store.putState).mockImplementation(async () => {
            generation.bump();

            return 'k';
        });

        await lists.confirmNameTag({ user_id: null, label: 'Guest' }, true);

        expect(store.deleteState).toHaveBeenCalledWith('name_tag');
        expect(store.putState).not.toHaveBeenCalledWith(
            'saved_names',
            expect.anything(),
        );
    });
});
