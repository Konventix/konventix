<?php

declare(strict_types=1);

namespace Konventix\Faq\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\Faq\Database\Factories\FaqCategoryFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A group of questions on the help page (D-FAQ-01). `published_at` null means
 * draft. `position`, `published_at` and `reference` are written by the Actions
 * only, never mass-assigned.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property int $position
 * @property CarbonImmutable|null $published_at
 * @property string|null $reference
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class FaqCategory extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<FaqCategoryFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['title', 'slug', 'description'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'position' => 'integer'];
    }

    /**
     * @return HasMany<FaqEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(FaqEntry::class, 'category_id')->orderBy('position')->orderBy('id');
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    protected static function newFactory(): FaqCategoryFactory
    {
        return FaqCategoryFactory::new();
    }
}
