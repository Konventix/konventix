/**
 * "Name @username" as one string, for the places that take text rather than a
 * component (a table cell's sub line, a select option). The username is left
 * out when it is not set (#788); see `PersonName.vue` for the markup form.
 */
export function personLabel(
    name: string | null | undefined,
    username: string | null | undefined,
): string {
    const handle = username ? `@${username}` : '';

    return [name, handle].filter(Boolean).join(' ');
}
