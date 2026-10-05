export type ManualServerMode = 'catalogue' | 'details';

/**
 * The mode the manual-server dialog renders. The catalogue can empty while
 * the dialog is open (every server deleted or disabled in another tab, then
 * a reload of the page's props), and "From catalogue" with nothing to pick
 * would leave a form nobody can submit and no switch to leave it by: with no
 * servers the typed form is the only mode.
 */
export function effectiveMode(
    mode: ManualServerMode,
    catalogueSize: number,
): ManualServerMode {
    return catalogueSize > 0 ? mode : 'details';
}

/** Where the dialog opens: the catalogue when it has servers. */
export function startMode(catalogueSize: number): ManualServerMode {
    return effectiveMode('catalogue', catalogueSize);
}
