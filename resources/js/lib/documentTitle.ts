/**
 * Inertia's head manager hands the title callback an already escaped page
 * title and writes the callback's result into `<title>` as HTML, on the
 * server (SSR) as in the browser. The suffix is the brand's name — tenant
 * text — so it is escaped here; otherwise a name like
 * `</title><script>…` would end the title element during SSR.
 */
export function escapeTitleText(text: string): string {
    return text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;');
}

export function documentTitle(title: string, suffix: string): string {
    const safeSuffix = escapeTitleText(suffix);

    return title ? `${title} - ${safeSuffix}` : safeSuffix;
}
