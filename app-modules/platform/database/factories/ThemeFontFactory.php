<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Platform\Models\ThemeFont;

/**
 * A font row whose file does not exist. Tests that serve the file write it
 * themselves onto a faked `media` disk at the row's `path`.
 *
 * @extends Factory<ThemeFont>
 */
class ThemeFontFactory extends Factory
{
    /** @var class-string<ThemeFont> */
    protected $model = ThemeFont::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $hash = Str::lower(Str::random(16));

        return [
            'display_name' => 'VT323 Regular',
            'family' => 'VT323',
            'weights' => [400],
            'styles' => ['normal'],
            'disk' => 'media',
            'path' => 'theme-fonts/'.Str::ulid().'/'.$hash.'.woff2',
            'file_hash' => $hash,
            'size_bytes' => 1024,
        ];
    }
}
