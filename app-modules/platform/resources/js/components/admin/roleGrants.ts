/**
 * The grants the role editor seeds its form with: the role's grants that
 * the rendered catalogue offers, in the role's order (#163). A grant the
 * catalogue hides — an operator-only capability left on a brand role from
 * before the marker existed — would otherwise be resubmitted unseen and
 * make every save fail; `permissions:sync` strips it server-side.
 */
export function editableGrants(
    granted: string[],
    catalog: { module: string; permissions: string[] }[],
): string[] {
    const rendered = new Set(catalog.flatMap((group) => group.permissions));

    return granted.filter((name) => rendered.has(name));
}
