<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Cached counters for interactions on a subject (ADR-0076).
 * Written via DB::table()->upsert() in Task 4, never incremented.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $module
 * @property string $subject_type
 * @property string $subject_id
 * @property int $reaction_count
 * @property int $comment_count
 * @property int $open_report_count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class InteractionSubjectCounter extends Model
{
    use BelongsToBrand;
    use HasFactory, HasUlids;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reaction_count' => 'integer',
            'comment_count' => 'integer',
            'open_report_count' => 'integer',
        ];
    }
}
