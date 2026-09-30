import { ref } from 'vue';
import type { EventDoorCheck } from './checks';
import { isValidTag } from './nameTag';
import type { CrewMember, NameTag } from './nameTag';
import { allDeltaEntries, getState, putState } from './store';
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

    session.onDelta(async (delta, superseded) => {
        // Older servers omit both fields: keep what is stored rather than clear it.
        if (delta.crew !== undefined) {
            crew.value = delta.crew;
            crewKnown.value = true;

            if (superseded()) {
                return;
            }

            await putState('crew', delta.crew);
        }

        if (delta.door_checks !== undefined) {
            eventChecks.value = delta.door_checks;

            if (superseded()) {
                return;
            }

            await putState('door_checks', delta.door_checks);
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

        // The device was wiped or re-paired while the sheet was open: `onReset`
        // already emptied the tag, and the next pairing asks again.
        if (
            !session.generation.isCurrent(gen) ||
            session.deviceToken.value === null
        ) {
            nameTag.value = null;

            return;
        }

        await putState('name_tag', tag);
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
