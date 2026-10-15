<?php

declare(strict_types=1);

namespace Konventix\Faq\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Faq\Database\Factories\FaqEntryFactory;
use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One question with its Markdown answer (D-FAQ-01). `slug` is the page anchor,
 * unique per brand across categories and entries (D-FAQ-03).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $category_id
 * @property string $question
 * @property string $slug
 * @property string $answer
 * @property FaqVisibility $visibility
 * @property int $position
 * @property CarbonImmutable|null $published_at
 * @property string|null $reference
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class FaqEntry extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<FaqEntryFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['question', 'slug', 'answer', 'visibility'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['visibility' => FaqVisibility::class, 'published_at' => 'datetime', 'position' => 'integer'];
    }

    /**
     * @return BelongsTo<FaqCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(FaqCategory::class, 'category_id');
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    protected static function newFactory(): FaqEntryFactory
    {
        return FaqEntryFactory::new();
    }
}
