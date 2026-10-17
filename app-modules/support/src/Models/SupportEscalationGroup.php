<?php

declare(strict_types=1);

namespace Konventix\Support\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Support\Database\Factories\SupportEscalationGroupFactory;

/**
 * A named list of people an operator can put into escalation stages (#495).
 *
 * The members live in `support_escalation_group_members`, the stage links in
 * `support_escalation_stage_groups`: composite-key tables without a model,
 * read and written with the query builder. The cascading foreign keys remove
 * both with the group. `operator_id` is a plain ULID of another module
 * (ADR-0014); the name is unique per operator.
 *
 * @property string $id
 * @property string $operator_id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SupportEscalationGroup extends Model
{
    /** @use HasFactory<SupportEscalationGroupFactory> */
    use HasFactory, HasUlids;

    protected $table = 'support_escalation_groups';

    protected $fillable = [
        'operator_id',
        'name',
    ];

    protected static function newFactory(): SupportEscalationGroupFactory
    {
        return SupportEscalationGroupFactory::new();
    }
}
