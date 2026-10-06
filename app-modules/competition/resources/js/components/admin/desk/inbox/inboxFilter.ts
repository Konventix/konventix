/**
 * The desk inbox's filters (spec A7.2): Live, Waiting, Unread, All. The
 * server sends the rooms in the inbox's order (competition room first,
 * then live → scheduled → pending → finished); a filter only narrows.
 * "Waiting" is a side's line the desk has not answered for three minutes,
 * or a game-server result waiting for the desk.
 */
export type InboxRoom = Konventix.Competition.Data.DeskInboxRoomData;

export type InboxFilter = 'live' | 'waiting' | 'unread' | 'all';

export type DeskPing = {
    roomId: string;
    kind: string;
    subjectId: string;
    at: string;
};

function isWaiting(room: InboxRoom): boolean {
    return room.waitingForDesk || room.serverResult !== null;
}

export function filterRooms(
    rooms: InboxRoom[],
    filter: InboxFilter,
): InboxRoom[] {
    switch (filter) {
        case 'live':
            return rooms.filter(
                (room) => room.kind === 'match' && room.state === 'live',
            );
        case 'waiting':
            return rooms.filter(isWaiting);
        case 'unread':
            return rooms.filter((room) => room.unread > 0);
        default:
            return rooms;
    }
}

export function waitingCount(rooms: InboxRoom[]): number {
    return rooms.filter(isWaiting).length;
}

/** A ping names its room; a row whose room does not exist yet is matched by subject. */
export function isPingFor(room: InboxRoom, ping: DeskPing): boolean {
    return (
        room.roomId === ping.roomId ||
        (room.kind === ping.kind && room.subjectId === ping.subjectId)
    );
}

/**
 * The side names as a room wall reads them: keyed by slot position, which
 * counts from 1 (a system line says "side 1 confirmed"). The server sends
 * the names in slot order.
 */
export function sideNameMap(room: InboxRoom): Record<string, string> {
    return Object.fromEntries(
        room.sideNames.map((name, index) => [String(index + 1), name]),
    );
}
