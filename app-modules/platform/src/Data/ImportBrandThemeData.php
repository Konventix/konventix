<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Illuminate\Validation\Rule;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An uploaded brand theme file (ADR-0008), validated on the way in — the
 * reading half of `BrandThemeExportData`, whose docblock carries the envelope
 * and override-marking reasoning.
 *
 * It is a second Data object rather than a second use of the export's
 * (ADR-0009: one per endpoint) because the two documents are not the same
 * shape. The export writes a reference block; the import must *ignore* it,
 * and anything else an author leaves in the file. Declaring only the keys
 * that mean something on the way in is what makes that true: laravel-data
 * maps the payload onto declared properties and drops the rest, so a stale,
 * partial or hand-mangled `authoringGuide` can never refuse a file whose
 * values are fine.
 *
 * Only the envelope is validated here — known token names, colour values,
 * BFSG contrast, shape ranges and fonts stay `ThemeDocumentValidator`'s
 * business, reached through `toThemeData()` and `UpdateBrandTheme` so an
 * import is refused exactly where a save would be.
 *
 * A v3 file may carry `shape` (merged onto the platform shape, so a
 * hand-written file names only what it changes) and `fonts`; a v1 or v2 file
 * carries neither and imports with today's look (D-THM-01).
 */
#[TypeScript]
final class ImportBrandThemeData extends Data
{
    /**
     * @param  array<string, string>  $tokens  Raw token name (no leading `--`) => CSS color, for light mode.
     * @param  array<string, string>  $darkTokens  The same, for `.dark`.
     * @param  array<int, string>|null  $overrides  The light tokens the file claims as the brand's own. `null` means the key was absent — see `own()`.
     * @param  array<int, string>|null  $darkOverrides  The same, for `.dark`.
     * @param  array<string, mixed>|null  $shape  v3 only; merged onto the platform shape.
     * @param  array<string, mixed>|null  $fonts  v3 only; `heading`/`body` family names or null.
     * @param  string|null  $name  Provenance of a catalogue export; the catalogue import names the new theme after it.
     */
    public function __construct(
        public string $format,
        public array $tokens,
        public array $darkTokens = [],
        public ?array $overrides = null,
        public ?array $darkOverrides = null,
        public ?array $shape = null,
        public ?array $fonts = null,
        public ?string $name = null,
    ) {}

    /**
     * The maps reduced to what the brand should actually store, as the
     * editor's own save form, validated by its rules — the one path into
     * `UpdateBrandTheme`.
     */
    public function toThemeData(): BrandThemeData
    {
        return BrandThemeData::validateAndCreate($this->themeFields());
    }

    /**
     * A file imported into the catalogue: the same reduction, named after
     * the file's own `name` (a catalogue export carries one) or the given
     * fallback.
     */
    public function toCatalogueThemeData(string $fallbackName): CatalogueThemeData
    {
        return CatalogueThemeData::validateAndCreate(['name' => $this->name ?? $fallbackName, ...$this->themeFields()]);
    }

    /**
     * The four theme fields both saves take, reduced from the file.
     *
     * @return array{tokens: array<string, string>, darkTokens: array<string, string>, shape: array<string, mixed>, fonts: array{heading: string|null, body: string|null}}
     */
    private function themeFields(): array
    {
        return [
            'tokens' => $this->own($this->tokens, $this->overrides),
            'darkTokens' => $this->own($this->darkTokens, $this->darkOverrides),
            'shape' => $this->shapeOrDefaults(),
            'fonts' => $this->fontsOrDefaults(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeOrDefaults(): array
    {
        return array_replace_recursive(ThemeShapeData::defaults()->toArray(), $this->shape ?? []);
    }

    /**
     * @return array{heading: string|null, body: string|null}
     */
    private function fontsOrDefaults(): array
    {
        $heading = $this->fonts['heading'] ?? null;
        $body = $this->fonts['body'] ?? null;

        return [
            'heading' => is_string($heading) ? $heading : null,
            'body' => is_string($body) ? $body : null,
        ];
    }

    /**
     * The values the file claims as the brand's own, which is what gets
     * stored; everything else stays unset so the brand keeps following the
     * platform default and keeps following it when that default moves.
     *
     * A missing marker list is not an empty one. A v1 file has no list and
     * its map is overrides only; a hand-written file that lists the four
     * colours its author cares about and no markers means those four are
     * theirs. Both read as "all of them", which is why `$names` is nullable
     * and `[]` is honoured as the genuinely empty case an export of an
     * unthemed brand writes.
     *
     * A name listed without a value in the map is dropped rather than
     * refused: it says nothing about what the colour should be.
     *
     * @param  array<string, string>  $values
     * @param  array<int, string>|null  $names
     * @return array<string, string>
     */
    private function own(array $values, ?array $names): array
    {
        if ($names === null) {
            return $values;
        }

        return array_intersect_key($values, array_flip($names));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'format' => ['required', 'string', Rule::in([BrandThemeExportData::FORMAT, BrandThemeExportData::FORMAT_V2, BrandThemeExportData::FORMAT_V1])],
            'tokens' => ['present', 'array'],
            'tokens.*' => ['required', 'string', 'max:64'],
            'darkTokens' => ['sometimes', 'array'],
            'darkTokens.*' => ['required', 'string', 'max:64'],
            'overrides' => ['sometimes', 'nullable', 'array'],
            'overrides.*' => ['required', 'string', 'max:64'],
            'darkOverrides' => ['sometimes', 'nullable', 'array'],
            'darkOverrides.*' => ['required', 'string', 'max:64'],
            'shape' => ['sometimes', 'nullable', 'array'],
            'fonts' => ['sometimes', 'nullable', 'array'],
            'name' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $formats = [
            'current' => BrandThemeExportData::FORMAT,
            'v2' => BrandThemeExportData::FORMAT_V2,
            'v1' => BrandThemeExportData::FORMAT_V1,
        ];

        return [
            'format.required' => __('The file is not a :current, :v2 or :v1 theme export.', $formats),
            'format.in' => __('The file is not a :current, :v2 or :v1 theme export.', $formats),
        ];
    }
}
