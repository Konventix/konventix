/**
 * The shape the profile page and "My contacts" share (#655, D-BDG-04/05).
 * `guest` sends a signed-out viewer to the login (the server's `auth`
 * middleware keeps the profile as the intended URL); the other states are a
 * member's. URLs come from the server, the client builds none.
 */
export type ConnectState =
    'guest' | 'none' | 'pending' | 'incoming' | 'connected' | 'blocked';

export type ConnectProp = {
    state: ConnectState;
    loginUrl?: string;
    requestUrl?: string;
    acceptUrl?: string | null;
    declineUrl?: string | null;
    withdrawUrl?: string | null;
    contactsUrl?: string;
};

export type SocialLinks = Record<string, string>;

/**
 * Where each social key resolves to on the open web; `null` for a key with no
 * canonical profile URL (a Discord name is copied, not opened). Shared by the
 * profile page and the contact cards.
 */
export const socialHref: Record<string, (value: string) => string | null> = {
    steam: (v) => `https://steamcommunity.com/id/${v}`,
    discord: () => null,
    twitch: (v) => `https://twitch.tv/${v}`,
    youtube: (v) => `https://youtube.com/@${v.replace(/^@/, '')}`,
    x: (v) => `https://x.com/${v}`,
    instagram: (v) => `https://instagram.com/${v}`,
    website: (v) => v,
};

export function socialEntries(links: SocialLinks) {
    return Object.entries(links)
        .filter(([key]) => key in socialHref)
        .map(([key, value]) => ({ key, value, href: socialHref[key]!(value) }));
}
