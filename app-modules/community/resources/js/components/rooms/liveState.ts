import { trans, transChoice } from 'laravel-vue-i18n';
import { handleLabel } from './handle';
import type { WallLine } from './wall';

/**
 * The live half of a room's writability as plain data (spec A5, #352): what
 * the server pushes when a room is locked, unlocked, closed or reopened or a
 * person is muted or let off, and the sentences the compose box shows for it.
 * Plain functions, so the rules are readable without Vue and the composable
 * only decides *when* they run.
 *
 * The server sends the refusal in force (`notice`) and, for a mute, the
 * reason and expiry — never a sentence, because a broadcast leaves in the
 * moderator's language, not the reader's. The sentences below reuse the
 * catalog entries the server's own refusals use, so a pushed state and a
 * refused post read the same.
 *
 * `read_only` (a finished match or competition) arrives like the others:
 * the subject ending is pushed as `room.closed` with `notice: 'read_only'`,
 * and the wall learns it from its snapshot and every heartbeat. A wall that
 * opened read-only (`useRoomWall`'s `readOnly` option) ignores the pushes,
 * since nobody can lift that from the room, and lets the heartbeat reopen it.
 */
export type RoomNotice = 'room_locked' | 'room_closed' | 'read_only';

export type RoomStateEvent = {
    roomId: string;
    state: 'locked' | 'unlocked' | 'closed' | 'reopened';
    notice: RoomNotice | null;
    at: string;
};

export type MuteEvent = {
    roomId: string;
    muted: boolean;
    reason: string | null;
    expiresAt: string | null;
};

/** The sentence for the refusal in force; null for a room that takes lines. */
export function noticeSentence(notice: RoomNotice | null): string | null {
    switch (notice) {
        case 'room_locked':
            return trans(
                'The wall is locked right now. You cannot post at the moment.',
            );
        case 'room_closed':
            return trans(
                'The wall for this event has closed. You cannot post here any more.',
            );
        case 'read_only':
            return trans('This chat is read-only.');
        default:
            return null;
    }
}

/**
 * Whole seconds until `instant`, rounded up and at least one; null for no
 * expiry (an indefinite mute) or an instant that does not parse.
 */
export function secondsUntil(
    instant: string | null,
    now: number,
): number | null {
    if (instant === null) {
        return null;
    }

    const target = Date.parse(instant);

    return Number.isNaN(target)
        ? null
        : Math.max(1, Math.ceil((target - now) / 1000));
}

/** `ShoutboxWriteException::muted()`, in the reader's language. */
export function muteSentence(reason: string, seconds: number | null): string {
    if (seconds === null) {
        return trans('You cannot post for the rest of the event: :reason', {
            reason,
        });
    }

    const span =
        seconds < 60
            ? transChoice('{1} :count second|[2,*] :count seconds', seconds)
            : transChoice(
                  '{1} :count minute|[2,*] :count minutes',
                  Math.ceil(seconds / 60),
              );

    return trans('You cannot post for :span: :reason', { span, reason });
}

/**
 * What a screen reader hears for a line that arrived live: "@handle: text", and
 * for a line from the game server "@handle said in the game: text", so a
 * listener knows it did not come from the wall. Null for the viewer's own
 * line (they just typed it; pass '' where there is no viewer) and for a line
 * with no body (a tombstone, or one the server could not read back).
 */
export function announcementOf(
    line: WallLine,
    viewerId: string,
): string | null {
    if (
        line.body === null ||
        (viewerId !== '' && line.authorUserId === viewerId)
    ) {
        return null;
    }

    // The handle, never a real name (ADR-0065); an unlinked player in the
    // game is the in-game name.
    const name = line.authorUsername
        ? handleLabel(line.authorUsername)
        : (line.authorLabel ?? handleLabel(null));

    return line.source === 'game'
        ? trans(':name said in the game: :body', { name, body: line.body })
        : `${name}: ${line.body}`;
}
