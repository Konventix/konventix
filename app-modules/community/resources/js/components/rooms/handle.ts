import { trans } from 'laravel-vue-i18n';

/**
 * How a room names a person to a participant (ADR-0065, D-CMM-09): the
 * handle, `@username`, and a neutral "Participant" for somebody Community has
 * no handle for yet. The participant's payload carries no real name, so there
 * is none to fall back to — on the page, in a screen-reader announcement or
 * in the presence list. The console's desk inbox is the one place a name is
 * sent (ADR-0029); `WallLine` prefers it there.
 *
 * Plain text, no link: a room's lines and presence rows arrive over a socket
 * that every subscriber of the room shares, so a profile link — which depends
 * on the viewer (`OpenableProfiles`) — cannot ride along (see `TODO.md`).
 */
export function handleLabel(username: string | null | undefined): string {
    return username ? `@${username}` : trans('Participant');
}
