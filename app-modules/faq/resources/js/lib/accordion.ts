type Entry = Konventix.Faq.Data.FaqEntryPublicData;
type Category = Konventix.Faq.Data.FaqCategoryPublicData;

/** The entry slug an URL hash names, decoded; null for none or a broken escape. */
export function slugFromHash(hash: string): string | null {
    const raw = hash.startsWith('#') ? hash.slice(1) : hash;

    if (raw === '') {
        return null;
    }

    try {
        const slug = decodeURIComponent(raw);

        return slug === '' ? null : slug;
    } catch {
        return null;
    }
}

/** The text of rendered answer HTML, single-spaced: markup is never searched. */
export function stripTags(html: string): string {
    return html
        .replace(/<[^>]*>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

function matches(entry: Entry, needle: string): boolean {
    return (
        entry.question.toLowerCase().includes(needle) ||
        stripTags(entry.answerHtml).toLowerCase().includes(needle)
    );
}

/** The categories with only the entries matching the term; empty ones drop out. */
export function filterCategories(
    categories: Category[],
    term: string,
): Category[] {
    const needle = term.trim().toLowerCase();

    if (needle === '') {
        return categories;
    }

    return categories
        .map((category) => ({
            ...category,
            entries: category.entries.filter((entry) => matches(entry, needle)),
        }))
        .filter((category) => category.entries.length > 0);
}

export function countEntries(categories: Category[]): number {
    return categories.reduce(
        (total, category) => total + category.entries.length,
        0,
    );
}
