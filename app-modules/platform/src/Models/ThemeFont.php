<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Database\Factories\ThemeFontFactory;
use Konventix\Platform\Theming\ThemeFontFace;

/**
 * One WOFF2 file on the operator's font list (D-THM-03). Themes name a
 * font by `family`; a family may consist of several files (regular, bold,
 * italic). Served only by the application (`platform.theme-fonts.file`),
 * never by an external font service.
 *
 * @property string $id
 * @property string $display_name
 * @property string $family
 * @property list<int> $weights
 * @property list<string> $styles
 * @property string $disk
 * @property string $path
 * @property string $file_hash
 * @property int $size_bytes
 * @property string|null $uploaded_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ThemeFont extends Model
{
    /** @use HasFactory<ThemeFontFactory> */
    use HasFactory, HasUlids;

    /** The storage columns are set by `StoreThemeFont`, never mass-assigned. */
    protected $fillable = ['display_name', 'family', 'weights', 'styles'];

    public function fileUrl(): string
    {
        return route('platform.theme-fonts.file', ['font' => $this->getKey(), 'hash' => $this->file_hash], absolute: false);
    }

    public function face(): ThemeFontFace
    {
        return new ThemeFontFace(
            family: $this->family,
            url: $this->fileUrl(),
            weights: array_map(intval(...), $this->weights),
            styles: array_map(strval(...), $this->styles),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weights' => 'array',
            'styles' => 'array',
            'size_bytes' => 'integer',
        ];
    }

    protected static function newFactory(): ThemeFontFactory
    {
        return ThemeFontFactory::new();
    }
}
