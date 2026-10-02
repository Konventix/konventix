<?php

declare(strict_types=1);

namespace Konventix\Gallery\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Gallery\Database\Factories\GalleryImageFactory;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One photo of a gallery. `media_item_id` is a Platform media ULID (never a
 * model import); `sort_key` orders the grid (see the migration);
 * `storage_epoch` is the gallery epoch its files were last moved to.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $gallery_id
 * @property string $media_item_id
 * @property string|null $original_filename
 * @property string $sort_key
 * @property string|null $caption
 * @property string|null $alt_text
 * @property CarbonImmutable|null $captured_at
 * @property ImageProcessingState $processing_state
 * @property int $storage_epoch
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class GalleryImage extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<GalleryImageFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['gallery_id', 'media_item_id', 'original_filename', 'sort_key', 'caption', 'alt_text', 'captured_at', 'processing_state', 'storage_epoch'];

    /** @var array<string, mixed> */
    protected $attributes = ['processing_state' => 'pending', 'storage_epoch' => 1];

    /**
     * Capture-timed images sort by time, undated ones after them; both
     * after any hand-ordered (`m…`) key.
     */
    public static function sortKeyFor(?CarbonInterface $capturedAt, string $id): string
    {
        return 'n'.($capturedAt?->copy()->utc()->format('YmdHis') ?? '99999999999999').$id;
    }

    public static function manualSortKey(int $index): string
    {
        return sprintf('m%08d', $index);
    }

    /**
     * @return BelongsTo<Gallery, $this>
     */
    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'captured_at' => 'immutable_datetime',
            'processing_state' => ImageProcessingState::class,
            'storage_epoch' => 'integer',
        ];
    }

    protected static function newFactory(): GalleryImageFactory
    {
        return GalleryImageFactory::new();
    }
}
