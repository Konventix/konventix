/** A link target as pages hold it: a URL or a Wayfinder route object. */
export type Href = string | { url: string };

export function hrefUrl(href: Href): string {
    return typeof href === 'string' ? href : href.url;
}

/**
 * D-TBL-03 / Review Focus 4: a missing target (no permission, deleted
 * record) is plain text, never an empty or `href="null"` link.
 */
export function tableLinkKind(
    href: Href | null | undefined,
    external = false,
): 'text' | 'inertia' | 'anchor' {
    if (href === null || href === undefined || hrefUrl(href) === '') {
        return 'text';
    }

    return external ? 'anchor' : 'inertia';
}
