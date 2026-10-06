/**
 * The presence list as plain data (spec A5, #352): the room's people and,
 * in the event room, the people on the hub page, plus the transitions a
 * heartbeat answer and a `presence.changed` delta apply to them. Plain
 * functions over plain arrays, so the rules are readable without Vue.
 *
 * Rows are keyed by `ref`, the opaque per-room handle (`PresenceRef`) —
 * the list carries no account id (ADR-0064), and two people can share a
 * display name.
 */
export type Person = Konventix.Community.Data.ShoutboxPresenceData;

export type PresenceLists = { presence: Person[]; hub: Person[] };

export type PresenceDelta = {
    roomId: string;
    change: 'joined' | 'status' | 'left';
    group: 'room' | 'hub';
    ref: string;
    person: Person | null;
};

const RANK: Record<Person['status'], number> = {
    online: 0,
    away: 1,
    offline: 2,
};

/** Online before away, then by name — the order the server lists them in. */
export function sortPeople(people: Person[]): Person[] {
    return [...people].sort(
        (a, b) =>
            RANK[a.status] - RANK[b.status] ||
            (a.displayName ?? '').localeCompare(b.displayName ?? ''),
    );
}

/**
 * One delta into the lists. A join or a status flip replaces the row in its
 * group; someone who opens the room leaves the hub group, and someone
 * already in the room is never also "on the hub". A leave removes the row
 * from the group it names and from nowhere else.
 */
export function applyDelta(
    lists: PresenceLists,
    delta: PresenceDelta,
): PresenceLists {
    const without = (people: Person[]): Person[] =>
        people.filter((person) => person.ref !== delta.ref);

    if (delta.change === 'left' || delta.person === null) {
        return delta.group === 'room'
            ? { presence: without(lists.presence), hub: lists.hub }
            : { presence: lists.presence, hub: without(lists.hub) };
    }

    if (delta.group === 'room') {
        return {
            presence: sortPeople([...without(lists.presence), delta.person]),
            hub: without(lists.hub),
        };
    }

    const inRoom = lists.presence.some((person) => person.ref === delta.ref);

    return {
        presence: lists.presence,
        hub: inRoom
            ? without(lists.hub)
            : sortPeople([...without(lists.hub), delta.person]),
    };
}
