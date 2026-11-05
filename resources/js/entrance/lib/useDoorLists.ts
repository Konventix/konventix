import { ref } from 'vue';
import type { EventDoorCheck } from './checks';
import { applyPresenceEntry } from './evaluate';
import {
    forgetName,
    isValidTag,
    rememberName,
    sanitiseSavedNames,
} from './nameTag';
import type { CrewMember, NameTag } from './nameTag';
import { allDeltaEntries, deleteState, getState, putState } from './store';
import type { DoorSession } from './useDoorSession';

/**
 * What the door knows beside the scan itself (spec §6.2): who is at the door
 * (the name tag), the crew list it is picked from, and the event-wide checks.
 * All of it comes back after a reload from IndexedDB, none of it survives a
 * wipe.
 */
/** The state key of the typed names (#671). */
export const SAVED_NAMES_KEY = 'saved_names';

export function useDoorLists(session: DoorSession) {
    const crew = ref<CrewMember[]>([]);
    /**
     * False until a crew list has been stored or received: an empty list and
     * an unknown one differ (`isStale` is not evaluated for an unknown one).
     */
    const crewKnown = ref(false);
    const eventChecks = ref<EventDoorCheck[]>([]);
    const nameTag = ref<NameTag | null>(null);
    const nameTagOpen = ref(false);
    /**
     * Names typed under "Someone else", latest use first (#671). Personal
     * data like the crew list: on the device only, wiped with it.
     */
    const savedNames = ref<string[]>([]);
    /** Admissions the delta feed lists as checked in — the device-side half of "has entered before". */
    const feedEntered = ref<Set<string>>(new Set());

    session.onReset(() => {
        crew.value = [];
        crewKnown.value = false;
        eventChecks.value = [];
        nameTag.value = null;
        nameTagOpen.value = false;
        savedNames.value = [];
        feedEntered.value = new Set();
    });

    session.onHydrate(async () => {
        const storedCrew = await getState<CrewMember[]>('crew');

        crew.value = storedCrew ?? [];
        crewKnown.value = storedCrew !== undefined;
        eventChecks.value =
            (await getState<EventDoorCheck[]>('door_checks')) ?? [];

        const storedTag = await getState<unknown>('name_tag');
        nameTag.value = isValidTag(storedTag) ? storedTag : null;
        savedNames.value = sanitiseSavedNames(
            await getState<unknown>(SAVED_NAMES_KEY),
        );

        feedEntered.value = new Set(
            (await allDeltaEntries())
                .filter((e) => e.kind === 'checked_in')
                .map((e) => e.admission_id),
        );
    });

    session.onDeltaEntry(async (entry) => {
        applyPresenceEntry(feedEntered.value, entry);
    });

    /**
     * Writes one persisted value only while the pass is current, and takes it
     * back when the device was wiped or re-paired while the write was in
     * flight (the old event's data must not outlive the wipe on disk).
     */
    async function persist(
        key: string,
        value: unknown,
        superseded: () => boolean,
    ): Promise<boolean> {
        if (superseded()) {
            return false;
        }

        await putState(key, value);

        if (superseded()) {
            await deleteState(key);

            return false;
        }

        return true;
    }

    session.onDelta(async (delta, superseded) => {
        // Older servers omit both fields: keep what is stored rather than clear it.
        // A superseded pass touches neither memory nor disk, after every await.
        if (delta.crew !== undefined) {
            if (superseded()) {
                return;
            }

            crew.value = delta.crew;
            crewKnown.value = true;

            if (!(await persist('crew', delta.crew, superseded))) {
                return;
            }
        }

        if (delta.door_checks !== undefined) {
            if (superseded()) {
                return;
            }

            eventChecks.value = delta.door_checks;
            await persist('door_checks', delta.door_checks, superseded);
        }
    });

    function openNameTag(): void {
        nameTagOpen.value = true;
    }

    function closeNameTag(): void {
        nameTagOpen.value = false;
    }

    /**
     * The second step of changing hands: nothing applies before this. A typed
     * (or picked) free-text name is remembered only here, never while typing,
     * and only when the sheet says it is safe (`remember`: not a scanner burst).
     */
    async function confirmNameTag(
        tag: NameTag,
        remember = false,
    ): Promise<void> {
        const gen = session.generation.current();
        const superseded = () => !session.generation.isCurrent(gen);

        // A plain copy, not the object the sheet handed over: that one is a Vue
        // reactive proxy, which IndexedDB refuses to clone (DataCloneError), so
        // the name tag never reached the disk in a real browser.
        const plain: NameTag = { user_id: tag.user_id, label: tag.label };

        nameTag.value = plain;
        nameTagOpen.value = false;

        if (remember && tag.user_id === null) {
            savedNames.value = rememberName(savedNames.value, tag.label);
        }

        // A wipe or re-pairing during the write empties the tag (`onReset`) and
        // takes the stored copy back; the next pairing asks again.
        if (!(await persist('name_tag', plain, superseded))) {
            nameTag.value = null;

            return;
        }

        if (remember && tag.user_id === null) {
            await persist(SAVED_NAMES_KEY, [...savedNames.value], superseded);
        }
    }

    /** Forgets one typed name at once (a typo); the current name tag stays as it is. */
    async function removeSavedName(label: string): Promise<void> {
        const gen = session.generation.current();

        savedNames.value = forgetName(savedNames.value, label);
        await persist(
            SAVED_NAMES_KEY,
            [...savedNames.value],
            () => !session.generation.isCurrent(gen),
        );
    }

    return {
        crew,
        crewKnown,
        eventChecks,
        nameTag,
        nameTagOpen,
        savedNames,
        feedEntered,
        openNameTag,
        closeNameTag,
        confirmNameTag,
        removeSavedName,
    };
}

export type DoorLists = ReturnType<typeof useDoorLists>;
