<?php

declare(strict_types=1);

namespace Konventix\Support\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Support\Database\Factories\SupportEscalationStageFactory;

/**
 * One step of an operator's escalation ladder (#464): after `delay_minutes`
 * without a reaction, the stage's members are notified.
 *
 * The members live in `support_escalation_stage_members`, a table with a
 * composite key and no id of its own, so it has no model: the stage actions
 * read and write it with the query builder, and the cascading foreign key
 * removes the members with the stage. `operator_id` is a plain ULID of
 * another module (ADR-0014).
 *
 * @property string $id
 * @property string $operator_id
 * @property int $position
 * @property int $delay_minutes
 * @property bool $pause_at_night
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SupportEscalationStage extends Model
{
    /** @use HasFactory<SupportEscalationStageFactory> */
    use HasFactory, HasUlids;

    protected $table = 'support_escalation_stages';

    protected $fillable = [
        'operator_id',
        'position',
        'delay_minutes',
        'pause_at_night',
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
        ];
    }

    protected static function newFactory(): SupportEscalationStageFactory
    {
        return SupportEscalationStageFactory::new();
    }
}
