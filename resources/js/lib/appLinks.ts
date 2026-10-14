/**
 * The app schemes a link may hand to a program on the visitor's machine
 * (TeamSpeak, Discord, Steam, Mumble) — the same closed list as
 * `Konventix\Platform\Links\LinkTarget::APP_SCHEMES`, which validates it on
 * the server. A PHP test keeps the two lists in step.
 */
export const APP_SCHEMES = [
    'ts3server',
    'teamspeak',
    'discord',
    'steam',
    'mumble',
] as const;

/** The app scheme a URL opens, or null for a page link. */
export function appLinkScheme(url: string | null | undefined): string | null {
    const match = /^([a-z0-9+.-]+):\/\//i.exec((url ?? '').trim());
    const scheme = match?.[1].toLowerCase() ?? null;

    return scheme !== null &&
        (APP_SCHEMES as readonly string[]).includes(scheme)
        ? scheme
        : null;
}

/**
 * The app links among `next` that `previous` did not already hold — what a
 * save would newly put in front of every visitor, so the console warns once
 * per new link instead of on every save of a list that already had one.
 */
export function newAppLinks(
    next: (string | null | undefined)[],
    previous: (string | null | undefined)[],
): string[] {
    const known = new Set(previous.map((url) => (url ?? '').trim()));

    return [
        ...new Set(
            next
                .map((url) => (url ?? '').trim())
                .filter(
                    (url) => appLinkScheme(url) !== null && !known.has(url),
                ),
        ),
    ];
}
