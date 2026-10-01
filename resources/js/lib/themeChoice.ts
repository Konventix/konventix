/**
 * Which option the settings page shows as chosen (D-THM-07): the stored
 * choice while it still counts — offered with a file, and made in the
 * brand's current generation — otherwise none, i.e. "the site's default".
 * The same rule `pickThemeStylesheet()` applies to the stylesheet, so the
 * page never says one theme and wears another.
 */
export function storedChoiceId(
    selection: Konventix.Platform.Data.ThemeSelectionData | null,
): string | null {
    const choice = selection?.choice ?? null;

    if (
        selection === null ||
        choice === null ||
        choice.generation !== selection.generation
    ) {
        return null;
    }

    return selection.options.some(
        (option) => option.id === choice.themeId && option.url !== null,
    )
        ? choice.themeId
        : null;
}
