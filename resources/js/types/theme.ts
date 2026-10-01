/**
 * The fields of a theme form (ADR-0074): the brand theme editor's whole
 * form, the catalogue editor's form minus its `name`. Mirrors
 * `BrandThemeData` / `CatalogueThemeData`.
 */
export type ThemeFormFields = {
    tokens: Record<string, string>;
    darkTokens: Record<string, string>;
    shape: Konventix.Platform.Data.ThemeShapeData;
    fonts: Konventix.Platform.Data.ThemeFontsData;
};
