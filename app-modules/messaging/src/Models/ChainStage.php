<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One step of an operator's chain for one notice type (#649 AP3, D-NTF-03):
 * after `delay_minutes` without a reaction, the stage's targets are notified.
 *
 * The targets live in three composite-key tables without a model
 * (`messaging_chain_stage_members`, `_roles`, `_groups`); the save writes them
 * with the query builder and the cascading foreign keys remove them with the
 * stage. `brand_ids` null means every brand of the operator; a list limits the
 * stage to notices raised on those brands. `includes_on_call` adds whoever is
 * on call when the stage fires (D-NTF-10).
 *
 * @property string $id
 * @property string $operator_id
 * @property string $notice_type
 * @property int $position
 * @property int $delay_minutes
 * @property bool $pause_at_night
 * @property list<string>|null $brand_ids
 * @property bool $includes_on_call
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ChainStage extends Model
{
    use HasUlids;

    protected $table = 'messaging_chain_stages';

    protected $fillable = [
        'operator_id',
        'notice_type',
        'position',
        'delay_minutes',
        'pause_at_night',
        'brand_ids',
        'includes_on_call',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'delay_minutes' => 'integer',
            'pause_at_night' => 'boolean',
            'brand_ids' => 'array',
            'includes_on_call' => 'boolean',
        ];
    }
}
