/**
 * The presence list as plain data (spec A5, #352): the room's people and,
 * in the event room, the people on the hub page, plus the transitions a
 * heartbeat answer and a `presence.changed` delta apply to them. Plain
 * functions over plain arrays, so the rules are readable without Vue.
 *
 * Rows are keyed by `ref`, the opaque per-room handle (`PresenceRef`) —
 * the list carries no account id (ADR-0064) and no real name (ADR-0065);
 * `username` is the `@handle` the row prints.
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

/** Online before away, then by handle — the order the server lists them in. */
export function sortPeople(people: Person[]): Person[] {
    return [...people].sort(
        (a, b) =>
            RANK[a.status] - RANK[b.status] ||
            (a.username ?? '').localeCompare(b.username ?? ''),
    );
}

/**
 * One delta into the lists. A join or a status flip replaces the row in its
 * group; a leave removes the row from the group it names and from nowhere
 * else. **The hub group is kept raw**: a room join does not take the person
 * off it and a hub join is stored even for someone in the room, because the
 * room's `left` may arrive after a hub `joined` the socket dropped, and a
 * person who closed the room but is still on the hub page must not vanish.
 * What is shown is `visibleHub()`, filtered when it is drawn.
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
            hub: lists.hub,
        };
    }

    return {
        presence: lists.presence,
        hub: sortPeople([...without(lists.hub), delta.person]),
    };
}

/** The hub group as drawn: somebody in the room is listed there, not on the hub too. */
export function visibleHub(lists: PresenceLists): Person[] {
    const inRoom = new Set(lists.presence.map((person) => person.ref));

    return lists.hub.filter((person) => !inRoom.has(person.ref));
}
