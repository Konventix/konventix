/**
 * Console sidebar search (GitLab #544): matches the label in the current
 * locale, the label's English source text, and the group name in both. Pure,
 * so the component stays thin and the rules are testable.
 */

/** Lower-case, accents removed (NFD), ß -> ss, trimmed. */
export function normalizeSearch(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replace(/ß/g, 'ss')
        .trim();
}

export type SearchableItem = { label: string; labelSource: string };

export type SearchableGroup<T extends SearchableItem> = {
    /** The group name in the current locale. */
    label: string;
    /** The group name's English form. */
    source: string;
    items: T[];
};

export type SearchedItem<T extends SearchableItem> = {
    item: T;
    /** The English source text, set only when the match is English-only. */
    englishHint: string | null;
};

export type SearchedGroup<T extends SearchableItem> = Omit<
    SearchableGroup<T>,
    'items'
> & { items: SearchedItem<T>[] };

export function filterNavGroups<G extends SearchableGroup<SearchableItem>>(
    groups: G[],
    query: string,
): (Omit<G, 'items'> & { items: SearchedItem<G['items'][number]>[] })[] {
    const needle = normalizeSearch(query);

    return groups
        .map((group) => {
            const groupMatches =
                needle !== '' &&
                (normalizeSearch(group.label).includes(needle) ||
                    normalizeSearch(group.source).includes(needle));
            const localeHits: SearchedItem<G['items'][number]>[] = [];
            const englishHits: SearchedItem<G['items'][number]>[] = [];

            for (const item of group.items) {
                if (needle === '' || groupMatches) {
                    localeHits.push({ item, englishHint: null });
                } else if (normalizeSearch(item.label).includes(needle)) {
                    localeHits.push({ item, englishHint: null });
                } else if (normalizeSearch(item.labelSource).includes(needle)) {
                    englishHits.push({
                        item,
                        englishHint:
                            item.labelSource === item.label
                                ? null
                                : item.labelSource,
                    });
                }
            }

            return { ...group, items: [...localeHits, ...englishHits] };
        })
        .filter((group) => group.items.length > 0);
}
