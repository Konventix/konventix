/**
 * The {id, name, eventName} contract of Resources'
 * `registration.quota-form.categories` slot: opaque cross-module data to this
 * module (ADR-0004), so it is not a generated type.
 */
export type CategoryOption = {
    id: string;
    name: string;
    eventName: string | null;
};

export function categoryLabel(category: CategoryOption): string {
    return category.eventName
        ? `${category.name} (${category.eventName})`
        : category.name;
}
