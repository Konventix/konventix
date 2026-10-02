<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\Platform\Database\Factories\InteractionCommentFactory;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One comment on any module's subject (ADR-0076). Never imported outside
 * Platform: modules reach comments through Platform's actions and readers
 * (ArchitectureTest). `state`, the counters and the moderation pair are off
 * `$fillable` and written by the actions only.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $module
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $event_id
 * @property string|null $parent_id
 * @property string|null $author_user_id
 * @property string $body
 * @property CommentState $state
 * @property int $reaction_count
 * @property int $report_count
 * @property string|null $moderated_by_user_id
 * @property CarbonImmutable|null $moderated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class InteractionComment extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<InteractionCommentFactory> */
    use HasFactory, HasUlids;

    public const string PLATFORM_MODULE = 'platform';

    public const string COMMENT_TYPE = 'comment';

    protected $fillable = ['module', 'subject_type', 'subject_id', 'event_id', 'parent_id', 'author_user_id', 'body'];

    /**
     * @return HasMany<InteractionComment, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @param  Builder<InteractionComment>  $query
     * @return Builder<InteractionComment>
     */
    public function scopeForTarget(Builder $query, string $module, string $type, string $id): Builder
    {
        return $query->where('module', $module)->where('subject_type', $type)->where('subject_id', $id);
    }

    public function isOn(string $module, string $type, string $id): bool
    {
        return $this->module === $module && $this->subject_type === $type && $this->subject_id === $id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => CommentState::class,
            'reaction_count' => 'integer',
            'report_count' => 'integer',
            'moderated_at' => 'datetime',
        ];
    }

    protected static function newFactory(): InteractionCommentFactory
    {
        return InteractionCommentFactory::new();
    }
}
