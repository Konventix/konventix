<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Database\Factories\ThemeFactory;

/**
 * A theme (ADR-0074, D-THM-04): a catalogue theme the operator offers to
 * every brand, or a brand's own brand theme — one format, one editor.
 *
 * Deliberately NOT `BelongsToBrand`: a catalogue theme has no brand, and a
 * brand's page must see both its own theme and the catalogue ones it
 * offers. Every lookup names its scope explicitly (`catalogue()`,
 * `brandThemeOf()`), the same way `Brand` itself is read.
 *
 * @property string $id
 * @property string $scope
 * @property string|null $brand_id
 * @property string $name
 * @property ThemeDocumentData $document
 * @property string|null $css The compiled stylesheet, served by the app (ADR-0074).
 * @property string|null $css_hash
 * @property string|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Theme extends Model
{
    /** @use HasFactory<ThemeFactory> */
    use HasFactory, HasUlids;

    public const string SCOPE_CATALOGUE = 'catalogue';

    public const string SCOPE_BRAND = 'brand';

    /** `scope`, `brand_id`, `css` and `css_hash` are set by the Actions, never mass-assigned. */
    protected $fillable = ['name', 'document'];

    /** The stylesheet reaches a browser through its own URL, never inside a serialised row. */
    protected $hidden = ['css'];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeCatalogue(Builder $query): Builder
    {
        return $query->where('scope', self::SCOPE_CATALOGUE);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeBrandThemeOf(Builder $query, string $brandId): Builder
    {
        return $query->where('scope', self::SCOPE_BRAND)->where('brand_id', $brandId);
    }

    /**
     * Every column but the stylesheet bytes, for the lists every page reads
     * (the theme selection): the bytes reach a browser only through
     * `stylesheetUrl()` (ADR-0074).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithoutStylesheet(Builder $query): Builder
    {
        return $query->select(array_map(
            fn (string $column): string => $this->qualifyColumn($column),
            ['id', 'scope', 'brand_id', 'name', 'document', 'css_hash', 'created_by_user_id', 'created_at', 'updated_at'],
        ));
    }

    public function isCatalogue(): bool
    {
        return $this->scope === self::SCOPE_CATALOGUE;
    }

    /**
     * Root-relative, so the same URL works on every brand host and on the
     * admin host (plan "Resolved" 2). Null until the stylesheet was compiled.
     */
    public function stylesheetUrl(): ?string
    {
        return $this->css_hash === null
            ? null
            : route('platform.themes.stylesheet', ['theme' => $this->getKey(), 'hash' => $this->css_hash], absolute: false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document' => ThemeDocumentData::class,
        ];
    }

    protected static function newFactory(): ThemeFactory
    {
        return ThemeFactory::new();
    }
}
