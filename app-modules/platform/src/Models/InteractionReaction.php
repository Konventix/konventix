<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Database\Factories\InteractionReactionFactory;
use Konventix\Platform\Enums\ReactionTarget;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One like on a subject or comment (ADR-0076).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $user_id
 * @property ReactionTarget $target_kind
 * @property string $module
 * @property string $subject_type
 * @property string $subject_id
 * @property CarbonImmutable|null $created_at
 */
class InteractionReaction extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<InteractionReactionFactory> */
    use HasFactory, HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'target_kind', 'module', 'subject_type', 'subject_id'];

    /**
     * @param  Builder<InteractionReaction>  $query
     * @return Builder<InteractionReaction>
     */
    public function scopeForTarget(Builder $query, string $module, string $type, string $id): Builder
    {
        return $query->where('module', $module)->where('subject_type', $type)->where('subject_id', $id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_kind' => ReactionTarget::class,
        ];
    }

    protected static function newFactory(): InteractionReactionFactory
    {
        return InteractionReactionFactory::new();
    }
}
