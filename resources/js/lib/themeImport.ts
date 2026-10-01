/**
 * Shared by the two theme import forms (a brand's theme, the catalogue): the
 * error a failed upload shows, and the file an `<input type="file">` holds.
 */

/** The first error of an import form: a file error as it is, any other field prefixed with its name. */
export function firstImportError(
    errors: Record<string, string | undefined>,
): string | undefined {
    const key = Object.keys(errors).find((name) => errors[name]);

    if (key === undefined) {
        return undefined;
    }

    return key === 'file' ? errors[key] : `${key}: ${errors[key]}`;
}

export function fileFromChange(event: Event): File | null {
    return (event.target as HTMLInputElement).files?.[0] ?? null;
}
