import { ref } from 'vue';
import type { EventDoorCheck } from './checks';
import { isValidTag } from './nameTag';
import type { CrewMember, NameTag } from './nameTag';
import { allDeltaEntries, deleteState, getState, putState } from './store';
import type { DoorSession } from './useDoorSession';

/**
 * What the door knows beside the scan itself (spec §6.2): who is at the door
 * (the name tag), the crew list it is picked from, and the event-wide checks.
 * All of it comes back after a reload from IndexedDB, none of it survives a
 * wipe.
 */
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
    /** Admissions the delta feed lists as checked in — the device-side half of "has entered before". */
    const feedEntered = ref<Set<string>>(new Set());

    session.onReset(() => {
        crew.value = [];
        crewKnown.value = false;
        eventChecks.value = [];
        nameTag.value = null;
        nameTagOpen.value = false;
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

        feedEntered.value = new Set(
            (await allDeltaEntries())
                .filter((e) => e.kind === 'checked_in')
                .map((e) => e.admission_id),
        );
    });

    session.onDeltaEntry(async (entry) => {
        if (entry.kind === 'checked_in') {
            feedEntered.value.add(entry.admission_id);
        }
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

    /** The second step of changing hands: nothing applies before this. */
    async function confirmNameTag(tag: NameTag): Promise<void> {
        const gen = session.generation.current();

        nameTag.value = tag;
        nameTagOpen.value = false;

        // A wipe or re-pairing during the write empties the tag (`onReset`) and
        // takes the stored copy back; the next pairing asks again.
        if (
            !(await persist(
                'name_tag',
                tag,
                () => !session.generation.isCurrent(gen),
            ))
        ) {
            nameTag.value = null;
        }
    }

    return {
        crew,
        crewKnown,
        eventChecks,
        nameTag,
        nameTagOpen,
        feedEntered,
        openNameTag,
        closeNameTag,
        confirmNameTag,
    };
}

export type DoorLists = ReturnType<typeof useDoorLists>;
