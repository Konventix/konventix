<?php

declare(strict_types=1);

namespace Konventix\Gallery\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\Gallery\Database\Factories\GalleryFactory;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A brand's photo gallery (ADR-0077, D-GAL-01), optionally tied to an event
 * by its ULID. `state`, `published_at` and `storage_epoch` are written by
 * actions only (`forceFill`): the epoch counts visibility changes that move
 * stored files, and an image behind it is still being moved (D-GAL-06).
 *
 * @property string $id
 * @property string $brand_id
 * @property string|null $event_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $cover_image_id
 * @property GalleryVisibility $visibility
 * @property CommentMode $comment_mode
 * @property GalleryState $state
 * @property CarbonImmutable|null $published_at
 * @property int $storage_epoch
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Gallery extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<GalleryFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['event_id', 'name', 'slug', 'description', 'cover_image_id', 'visibility', 'comment_mode'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'visibility' => 'public',
        'comment_mode' => 'open',
        'state' => 'draft',
        'storage_epoch' => 1,
    ];

    /**
     * @return HasMany<GalleryImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(GalleryImage::class);
    }

    /**
     * @return HasMany<GalleryImage, $this>
     */
    public function readyImages(): HasMany
    {
        return $this->images()->where('processing_state', ImageProcessingState::Ready)->orderBy('sort_key')->orderBy('id');
    }

    /**
     * @return BelongsTo<GalleryImage, $this>
     */
    public function coverImage(): BelongsTo
    {
        return $this->belongsTo(GalleryImage::class, 'cover_image_id');
    }

    public function isPublished(): bool
    {
        return $this->state === GalleryState::Published;
    }

    public function isServedPublicly(): bool
    {
        return $this->state === GalleryState::Published && $this->visibility === GalleryVisibility::Public;
    }

    /**
     * Whether any image is still on an older storage epoch than the gallery.
     */
    public function isMoving(): bool
    {
        return GalleryImage::withoutBrandScope()->where('gallery_id', $this->id)->where('storage_epoch', '<', $this->storage_epoch)->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => GalleryVisibility::class,
            'comment_mode' => CommentMode::class,
            'state' => GalleryState::class,
            'published_at' => 'immutable_datetime',
            'storage_epoch' => 'integer',
        ];
    }

    protected static function newFactory(): GalleryFactory
    {
        return GalleryFactory::new();
    }
}
