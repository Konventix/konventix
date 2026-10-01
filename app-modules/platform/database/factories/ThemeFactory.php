<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;

/**
 * A catalogue theme with the platform defaults and no file yet. Tests that
 * need the file call `CompileThemeStylesheet` themselves, with the media
 * disk faked.
 *
 * @extends Factory<Theme>
 */
class ThemeFactory extends Factory
{
    /** @var class-string<Theme> */
    protected $model = Theme::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scope' => Theme::SCOPE_CATALOGUE,
            'brand_id' => null,
            'name' => 'Theme '.fake()->unique()->lexify('????'),
            'document' => ThemeDocumentData::defaults(),
        ];
    }

    public function forBrand(Brand $brand): static
    {
        return $this->state(fn (): array => [
            'scope' => Theme::SCOPE_BRAND,
            'brand_id' => $brand->getKey(),
            'name' => $brand->name,
        ]);
    }

    public function withDocument(ThemeDocumentData $document): static
    {
        return $this->state(fn (): array => ['document' => $document]);
    }
}
